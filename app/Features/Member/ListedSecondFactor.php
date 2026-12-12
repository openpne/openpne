<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Models\Member;

/** Member::holdsSecondFactor() for a row of a list: reads raw columns and a preloaded `passkeys_exists`, so no row decrypts a secret or runs a query. */
final class ListedSecondFactor
{
    /** The caller's query must carry withExists('passkeys'). */
    public static function held(Member $member): bool
    {
        return (filled($member->getRawOriginal('two_factor_secret')) && filled($member->getRawOriginal('two_factor_confirmed_at')))
            || (bool) $member->getAttribute('passkeys_exists');
    }
}
