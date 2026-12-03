<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;

/**
 * The checks the guard and `auth.session` make at the door, repeated on a row the caller has locked:
 * a request that passed the door before a revocation or a password change committed may otherwise
 * persist a credential after it (docs/internals/sessions.md, "Revocation").
 */
final class SessionCredential
{
    public static function stillHolds(Session $session, Member $locked): bool
    {
        $name = Auth::getDefaultDriver();
        /** @var SessionGuard $guard */
        $guard = Auth::guard($name);

        if ($locked->is_login_rejected || (int) $session->get($guard->generationKey(), 0) !== (int) $locked->session_generation) {
            return false;
        }

        $signedInWith = $session->get('password_hash_'.$name);
        $current = $locked->getAuthPassword();

        // auth.session stores and checks no hash for a member without a password.
        if (! is_string($signedInWith)) {
            return $current === null || $current === '';
        }

        // auth.session also takes the raw hash an older framework stored.
        return is_string($current)
            && (hash_equals($guard->hashPasswordForCookie($current), $signedInWith) || hash_equals($current, $signedInWith));
    }
}
