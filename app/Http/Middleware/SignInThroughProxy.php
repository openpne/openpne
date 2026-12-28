<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\ProxySignIn\ProxySignIn;
use App\Auth\TwoFactorLoginRequest;
use App\Features\Auth\PasskeyChallenge;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the login in step with the person an access proxy vouches for (docs/internals/security.md,
 * "Signing in through an access proxy"). Ahead of SetLocale, which reads the member's language.
 */
final class SignInThroughProxy
{
    /** In the session: whom the proxy vouched for while the login was in use, as a digest. */
    public const string SESSION_KEY = 'proxy_sign_in';

    /** On the request while the proxy's word signs a member in, which opens no admin panel (StampAdminEntry). */
    public const string SIGNING_IN = 'openpne.proxy_sign_in.under_way';

    public function handle(Request $request, Closure $next): Response
    {
        if (ProxySignIn::enabled()) {
            $this->follow($request);
        }

        return $next($request);
    }

    private function follow(Request $request): void
    {
        $address = ProxySignIn::address($request);
        $person = $address === null ? null : hash('sha256', $address);

        $member = Auth::guard('member')->user();
        if ($member !== null) {
            $before = $request->session()->get(self::SESSION_KEY);
            if ($before === $person) {
                return;
            }

            // A login by password, or one from before the setting was turned on, is taken as this person's unless the address is another member's.
            $owner = $before === null ? ProxySignIn::memberOf((string) $address) : null;
            if ($before === null && ($owner === null || $owner->is($member))) {
                $request->session()->put(self::SESSION_KEY, $person);

                return;
            }

            Auth::guard('member')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        // Only for a page: the requests one page makes at once would each begin a login of their own.
        if ($address === null || ! $request->isMethod('GET') || ! StartSession::isPageNavigation($request)) {
            return;
        }

        $owner = ProxySignIn::memberOf($address);
        if ($owner === null || $owner->is_login_rejected) {
            $request->attributes->set(ProxySignIn::REFUSED, $owner === null ? ProxySignIn::UNKNOWN : ProxySignIn::STOPPED);

            return;
        }

        $request->attributes->set(self::SIGNING_IN, true);
        Auth::guard('member')->login($owner);
        $request->attributes->remove(self::SIGNING_IN);
        // What a half-finished sign-in by password left.
        $request->session()->forget(['login.id', TwoFactorLoginRequest::GENERATION, PasskeyChallenge::SLOT, PasskeyChallenge::OPTIONS_SLOT]);
        $request->session()->put(self::SESSION_KEY, $person);
    }
}
