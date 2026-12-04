<?php

namespace App\Listeners\Auth;

use App\Auth\Reauth\ReauthLogin;
use App\Auth\SessionGuard;
use App\Models\Member;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Auth;

/**
 * The framework's logout dispatches this after dropping the user from the session but before the
 * caller invalidates it, so the login's identifier is still there to end (docs/internals/security.md, "Grants").
 */
class EndReauthLogin
{
    public function handle(Logout $event): void
    {
        if ($event->guard !== 'member' || ! $event->user instanceof Member) {
            return;
        }

        $session = app('session.store');
        $identifier = ReauthLogin::identifier($session);
        if ($identifier === null) {
            return;
        }

        $guard = Auth::guard('member');
        assert($guard instanceof SessionGuard);
        $signedInAt = $session->get($guard->signedInAtKey());

        ReauthLogin::end((int) $event->user->getKey(), $identifier, is_int($signedInAt) ? $signedInAt : null);
    }
}
