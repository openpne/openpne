<?php

declare(strict_types=1);

namespace App\Features\Auth\Actions;

use App\Features\Auth\RegistrationTokenSource;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\SecurityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Never touches an address with a live administrator invite: that grant is keyed by address, so a
 * later registration of it would still make an administrator (docs/internals/administrators.md, "Inviting an administrator").
 */
class RevokeRegistrationLink
{
    /** Whether a live link was removed; false when the row was used, expired or is out of reach meanwhile. */
    public function __invoke(int $tokenId, Member $actor): bool
    {
        $removed = self::revocable()->whereKey($tokenId)->delete();

        if ($removed === 0) {
            return false;
        }

        rescue(fn () => SecurityLog::event('registration.link_revoked', ['token_id' => $tokenId, 'actor' => (int) $actor->getKey()]));

        return true;
    }

    /**
     * The rows the admin list shows and this may remove: one predicate for both, so the list never
     * offers a row the revoke would refuse.
     *
     * @return Builder<RegistrationToken>
     */
    public static function revocable(): Builder
    {
        return RegistrationToken::query()
            ->live()
            ->where('source', '!=', RegistrationTokenSource::AdminRoleInvite->value)
            ->whereNotExists(static function (QueryBuilder $invite): void {
                $invite->selectRaw('1')
                    ->from('admin_role_invites')
                    ->whereColumn('admin_role_invites.email', 'registration_tokens.email')
                    ->where('admin_role_invites.expires_at', '>', now()->getTimestamp());
            });
    }
}
