<?php

declare(strict_types=1);

namespace App\Features\AiProposals\Actions;

use App\Admin\Operations\PanelOperationRecorder;
use App\Features\AiProposals\DecisionResult;
use App\Features\AiProposals\ProposalAction;
use App\Features\AiProposals\ProposalState;
use App\Features\AiProposals\Standing;
use App\Features\Member\Actions\AdministratorRoleHeld;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Models\AiProposal;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Throwable;

/**
 * Carries the proposal out, with the Actions the panel's own lists use. The only caller is the admin screen; no tool
 * reaches this (docs/internals/ai-proposals.md, "The decision").
 */
class ApproveProposal
{
    public function __construct(private readonly PanelOperationRecorder $recorder, private readonly RejectMemberLogin $reject) {}

    /** @param  string  $shown  Standing::digest() of the page the administrator pressed on */
    public function __invoke(AiProposal $proposal, Member $actor, string $shown): DecisionResult
    {
        $standing = Standing::of($proposal, $actor);
        if ($standing->obstacle !== null || ! hash_equals($standing->digest(), $shown)) {
            return $proposal->state === ProposalState::Waiting ? DecisionResult::ChangedSinceShown : DecisionResult::NotWaiting;
        }

        // Taken before the operation, so that of two administrators one carries it out. Not one transaction with it:
        // a deletion removes the files after its own commit. A process that dies in between leaves it approved and
        // undone, and the AI may then propose it again.
        if (! DeclineProposal::settle($proposal, $actor, ProposalState::Approved)) {
            return DecisionResult::NotWaiting;
        }

        $by = ['proposal' => $proposal->id, 'ai' => $proposal->proposer?->name];
        try {
            if ($proposal->action === ProposalAction::DeletePost) {
                $post = $standing->posts[0]['post'];
                $this->recorder->deleting($post->record, $post->delete(...), $by);
            } else {
                ($this->reject)($proposal->member, $actor, $by);
            }
        } catch (AdministratorRoleHeld|ModelNotFoundException) {
            self::reopen($proposal);

            return DecisionResult::ChangedSinceShown;
        } catch (Throwable $failed) {
            self::reopen($proposal);

            throw $failed;
        }

        AiProposal::query()->whereKey($proposal->id)->update(['explanation' => null, 'posts' => json_encode(DeclineProposal::withoutQuotes($proposal))]);
        rescue(fn () => SecurityLog::event('ai_proposal.approved', ['proposal_id' => $proposal->id, 'admin_member_id' => $actor->getKey(), 'target' => $proposal->target]));

        return DecisionResult::Done;
    }

    private static function reopen(AiProposal $proposal): void
    {
        AiProposal::query()->whereKey($proposal->id)->where('state', ProposalState::Approved)
            ->update(['state' => ProposalState::Waiting, 'waiting_target' => $proposal->target, 'decided_by' => null, 'decided_at' => null]);
    }
}
