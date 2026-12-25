<?php

declare(strict_types=1);

namespace App\Features\AiProposals\Actions;

use App\Features\AiProposals\ProposalState;
use App\Models\AiProposal;
use App\Models\Member;
use App\Support\SecurityLog;

class DeclineProposal
{
    public function __invoke(AiProposal $proposal, Member $actor): bool
    {
        if (! self::settle($proposal, $actor, ProposalState::Declined)) {
            return false;
        }

        // What the AI wrote and quoted about a member is of no use after the answer.
        AiProposal::query()->whereKey($proposal->id)->update(['explanation' => null, 'posts' => json_encode(self::withoutQuotes($proposal))]);
        rescue(fn () => SecurityLog::event('ai_proposal.declined', ['proposal_id' => $proposal->id, 'admin_member_id' => $actor->getKey(), 'target' => $proposal->target]));

        return true;
    }

    /** One statement on the row, so a proposal is answered once however many press at the same time. */
    public static function settle(AiProposal $proposal, Member $actor, ProposalState $state): bool
    {
        return AiProposal::query()->whereKey($proposal->id)->waiting()->update([
            'state' => $state, 'waiting_target' => null, 'decided_by' => $actor->getKey(), 'decided_at' => now(),
        ]) === 1;
    }

    /** @return list<array<string, mixed>> */
    public static function withoutQuotes(AiProposal $proposal): array
    {
        return array_map(static fn (array $post): array => ['quote' => null] + $post, $proposal->posts);
    }
}
