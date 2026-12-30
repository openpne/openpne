<?php

declare(strict_types=1);

namespace App\Features\Auth;

use App\Auth\TwoFactorLoginRequest;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

/** What a member with a second factor is still asked once an account elsewhere has said who they are, as after a password. */
final class SecondLoginStep
{
    /** The provider's name while the first step was one of those, which the second and the notices about it tell. */
    public const string VIA = 'login.via';

    public static function via(Request $request): ?string
    {
        $via = $request->hasSession() ? $request->session()->get(self::VIA) : null;

        return is_string($via) ? $via : null;
    }

    /** Null for a member who holds none. */
    public static function begin(Session $session, Member $member, string $via): ?RedirectResponse
    {
        $session->forget(self::VIA);
        if ($member->hasEnabledTwoFactorAuthentication()) {
            app(PasskeyChallenge::class)->end($session);
            $session->put(['login.id' => $member->getKey(), 'login.remember' => false, TwoFactorLoginRequest::GENERATION => (int) $member->session_generation, self::VIA => $via]);
            TwoFactorAuthenticationChallenged::dispatch($member);

            return redirect()->route('two-factor.login');
        }
        if (! $member->holdsSecondFactor()) {
            return null;
        }
        app(PasskeyChallenge::class)->start($session, $member);
        $session->put(self::VIA, $via);

        return redirect()->route('login.passkey');
    }
}
