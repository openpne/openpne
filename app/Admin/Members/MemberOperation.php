<?php

declare(strict_types=1);

namespace App\Admin\Members;

use App\Features\AiProposals\ProposalLeave;
use App\Features\Member\ListedSecondFactor;
use App\Models\Member;
use App\Support\Feature;

/** What the member list offers on one member. None of these opens the member's account to the administrator. */
enum MemberOperation: string
{
    case GrantAdministrator = 'grant-administrator';
    case RevokeAdministrator = 'revoke-administrator';
    case RejectLogin = 'reject-login';
    case AllowLogin = 'allow-login';
    case LetPropose = 'let-propose';
    case StopProposing = 'stop-proposing';
    case LetProposeSettings = 'let-propose-settings';
    case StopProposingSettings = 'stop-proposing-settings';
    case RemoveSecondFactor = 'remove-second-factor';
    case Withdraw = 'withdraw';

    /** Those that leave a way in which outlives the session (docs/internals/administrators.md, "The panel's entry"). */
    public function needsFreshProof(): bool
    {
        return $this === self::GrantAdministrator || $this === self::RemoveSecondFactor;
    }

    /**
     * @param  Member  $member  loaded withExists('passkeys')
     * @return list<self>
     */
    public static function offered(Member $member, Member $actor): array
    {
        return array_values(array_filter(self::cases(), fn (self $operation): bool => $operation->isOfferedOn($member, $actor)));
    }

    public function isOfferedOn(Member $member, Member $actor): bool
    {
        // The primary member (id 1), who can never be withdrawn, is most often who set the site up: once their role is taken, a successor has to be able to keep them out.
        $rejectable = ! $member->isAdministrator();
        $self = $member->is($actor);

        return match ($this) {
            self::GrantAdministrator => ! $member->isAdministrator() && ! $member->isAiAccount() && ! $member->is_login_rejected,
            self::RevokeAdministrator => $member->isAdministrator() && ! $self,
            self::RejectLogin => $rejectable && ! $member->is_login_rejected,
            self::AllowLogin => (bool) $member->is_login_rejected,
            self::LetPropose => self::mayBeLet($member, ProposalLeave::Posts),
            self::StopProposing => $member->mayPropose(ProposalLeave::Posts),
            self::LetProposeSettings => self::mayBeLet($member, ProposalLeave::Settings),
            self::StopProposingSettings => $member->mayPropose(ProposalLeave::Settings),
            self::RemoveSecondFactor => ListedSecondFactor::held($member) && ! $self,
            self::Withdraw => $rejectable && (int) $member->getKey() !== 1,
        };
    }

    private static function mayBeLet(Member $member, ProposalLeave $about): bool
    {
        return $member->isAiAccount() && ! $member->mayPropose($about) && ! $member->is_login_rejected && Feature::Mcp->enabled();
    }
}
