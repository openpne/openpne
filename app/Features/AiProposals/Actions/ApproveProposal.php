<?php

declare(strict_types=1);

namespace App\Features\AiProposals\Actions;

use App\Admin\Operations\PanelOperationRecorder;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Features\AiProposals\DecisionResult;
use App\Features\AiProposals\ProposableSetting;
use App\Features\AiProposals\ProposalAction;
use App\Features\AiProposals\ProposalState;
use App\Features\AiProposals\ProposedPost;
use App\Features\AiProposals\SettingMoved;
use App\Features\AiProposals\Standing;
use App\Features\Member\Actions\AdministratorRoleHeld;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Models\AiProposal;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SecurityLog;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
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

        $by = ['proposal' => $proposal->id, 'ai' => $proposal->proposer_id];
        try {
            $post = $standing->posts[0]['post'] ?? null;
            match ($proposal->action) {
                ProposalAction::DeletePost => $this->recorder->deleting($post->record, $post->delete(...), $by),
                ProposalAction::StopLogin => ($this->reject)($proposal->member, $actor, $by),
                ProposalAction::ChangeSetting => self::change($proposal, $standing->change['setting'], $actor, $by),
            };
        } catch (AdministratorRoleHeld|ModelNotFoundException|SettingMoved) {
            self::reopen($proposal);

            return DecisionResult::ChangedSinceShown;
        } catch (Throwable $failed) {
            // A deletion can fail after its commit, on a file: the post is gone and there is nothing left to approve.
            if ($proposal->action !== ProposalAction::DeletePost || ProposedPost::standing($standing->posts[0]['post']->kind, (int) $standing->posts[0]['post']->record->getKey()) !== null) {
                self::reopen($proposal);
            }

            throw $failed;
        }

        AiProposal::query()->whereKey($proposal->id)->update(['explanation' => null, 'posts' => json_encode(DeclineProposal::withoutQuotes($proposal))]);
        rescue(fn () => SecurityLog::event('ai_proposal.approved', ['proposal_id' => $proposal->id, 'admin_member_id' => $actor->getKey(), 'target' => $proposal->target]));

        return DecisionResult::Done;
    }

    /**
     * @param  array<string, mixed>  $by
     *
     * @throws SettingMoved
     */
    private static function change(AiProposal $proposal, ProposableSetting $setting, Member $actor, array $by): void
    {
        $before = SettingsSnapshot::ofSettings([$setting->key]);
        // A registration share-locks the row of its mode, which a first write can deadlock with (RegistrationSettings).
        if (! DB::transaction(static fn (): bool => $setting->change($proposal->setting['before'], $proposal->setting['after']), attempts: 3)) {
            throw new SettingMoved;
        }
        // Again, now that others read the new value: a page drawn before the commit has put the old one back.
        app(SnsSettingService::class)->clearCache();
        $before->record($setting->screen, $actor, $by);
    }

    private static function reopen(AiProposal $proposal): void
    {
        $taken = AiProposal::query()->whereKey($proposal->id)->where('state', ProposalState::Approved);
        try {
            $taken->update(['state' => ProposalState::Waiting, 'waiting_target' => $proposal->target, 'decided_by' => null, 'decided_at' => null]);
        } catch (UniqueConstraintViolationException) {
            // The AI has proposed the same again meanwhile, and that one waits.
            $taken->delete();
        }
    }
}
