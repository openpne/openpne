<?php

declare(strict_types=1);

namespace App\Admin\Members;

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
        // Neither the primary member (id 1) nor an administrator is withdrawable, nor can have login rejected.
        $removable = (int) $member->getKey() !== 1 && ! $member->isAdministrator();
        $self = $member->is($actor);

        return match ($this) {
            self::GrantAdministrator => ! $member->isAdministrator() && ! $member->isAiAccount() && ! $member->is_login_rejected,
            self::RevokeAdministrator => $member->isAdministrator() && ! $self,
            self::RejectLogin => $removable && ! $member->is_login_rejected,
            self::AllowLogin => (bool) $member->is_login_rejected,
            self::LetPropose => $member->isAiAccount() && ! $member->mayPropose() && ! $member->is_login_rejected && Feature::Mcp->enabled(),
            self::StopProposing => $member->mayPropose(),
            self::RemoveSecondFactor => ListedSecondFactor::held($member) && ! $self,
            self::Withdraw => $removable,
        };
    }
}
