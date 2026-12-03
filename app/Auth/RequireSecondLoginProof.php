<?php

namespace App\Auth;

use App\Features\Auth\PasskeyChallenge;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;

/**
 * A member who holds a passkey never signs in on the password alone
 * (docs/internals/security.md, "Member passkeys"). Fortify resolves this step only while its
 * two-factor feature is on.
 */
class RequireSecondLoginProof extends RedirectIfTwoFactorAuthenticatable
{
    public function handle($request, $next)
    {
        $member = $this->validateCredentials($request);

        if ($member->hasEnabledTwoFactorAuthentication()) {
            app(PasskeyChallenge::class)->end($request->session());
            $request->session()->put(TwoFactorLoginRequest::GENERATION, (int) $member->session_generation);

            return $this->twoFactorChallengeResponse($request, $member);
        }

        if (! $member->holdsSecondFactor()) {
            return $next($request);
        }

        app(PasskeyChallenge::class)->start($request->session(), $member);

        return redirect()->route('login.passkey');
    }
}
