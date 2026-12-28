<?php

declare(strict_types=1);

namespace App\Admin\Members;

use App\Auth\External\ExternalSignInOnly;
use App\Features\AiProposals\ProposalLeave;
use App\Features\Member\ExternalAccounts;
use App\Features\Member\ListedSecondFactor;
use App\Models\Member;
use App\Support\Feature;
use Closure;
use Illuminate\Database\Eloquent\Builder;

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
    case DisconnectAccounts = 'disconnect-accounts';
    case Withdraw = 'withdraw';

    /** @return array<int|string, string|Closure> for withExists() and loadExists() */
    public static function exists(): array
    {
        return ['passkeys', 'externalAccounts as replaceable_accounts_exists' => static fn (Builder $accounts): Builder => $accounts->whereIn('issuer_hash', ExternalAccounts::issuersByAddress())];
    }

    /** Those that leave a way in which outlives the session (docs/internals/administrators.md, "The panel's entry"). */
    public function needsFreshProof(): bool
    {
        return in_array($this, [self::GrantAdministrator, self::RemoveSecondFactor, self::DisconnectAccounts], true);
    }

    /**
     * @param  Member  $member  loaded withExists(self::exists())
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
            // Elsewhere a new password does it; here the member's address connects the account they have now.
            self::DisconnectAccounts => ! $self && (bool) $member->getAttribute('replaceable_accounts_exists') && filled($member->email) && ExternalSignInOnly::inForce(),
            self::Withdraw => $rejectable && (int) $member->getKey() !== 1,
        };
    }

    private static function mayBeLet(Member $member, ProposalLeave $about): bool
    {
        return $member->isAiAccount() && ! $member->mayPropose($about) && ! $member->is_login_rejected && Feature::Mcp->enabled();
    }
}
