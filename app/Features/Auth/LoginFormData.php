<?php

namespace App\Features\Auth;

use App\Auth\External\Provider;
use App\Captcha\Captcha;
use App\Models\Member;
use App\Support\SiteMail;
use App\Support\ThrottleAddress;
use Illuminate\Http\Request;

/**
 * The login form's render state (registration link, CAPTCHA gate). Shared by Fortify's login view
 * and the loginForm gadget so the two cannot drift; recomputing within a request is deterministic
 * (same IP, same throttle state).
 */
class LoginFormData
{
    /** @return array{mail: bool, loginId: bool, registrationOpen: bool, captchaRequired: bool, providers: list<array{key: string, name: string}>, challengeUrl: string} */
    public static function for(Request $request): array
    {
        $captcha = app(Captcha::class);

        return [
            'mail' => SiteMail::enabled(),
            'loginId' => self::takesLoginId(),
            // Show the "register" link only when open entry actually exists, so it is never a 404.
            'registrationOpen' => RegistrationMode::current()->allowsOpenRegistration(),
            // Surface the challenge once this IP has tripped the failure threshold, so the widget is
            // on the form before the gated submit needs it.
            'captchaRequired' => $captcha->enabled() && app(LoginThrottle::class)->challengeRequired(ThrottleAddress::of($request)),
            'providers' => array_values(array_map(static fn (Provider $provider): array => ['key' => $provider->key, 'name' => $provider->name], Provider::all())),
            'challengeUrl' => route('altcha.challenge'),
        ];
    }

    /** Kept while anyone signs in with an ID, whatever the setting says by now. */
    public static function takesLoginId(): bool
    {
        return SiteMail::optionalForMembers() || Member::where('login_id', '>', '')->exists();
    }
}
