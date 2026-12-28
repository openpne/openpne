<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\ProxySignIn\ProxySignIn;
use App\Auth\SessionGuard;
use App\Auth\TwoFactorLoginRequest;
use App\Auth\VouchedAddress;
use App\Features\Auth\PasskeyChallenge;
use App\Models\Member;
use App\Support\ReadOnlySite;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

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

    /** On a request for a new password, which is a guest's while the login goes on. */
    public const string RECOVERING = 'openpne.proxy_sign_in.recovering';

    private const array RECOVERY_ROUTES = ['password.*', 'password_help', 'password_help.*'];

    private const int RETRY_AFTER_SECONDS = 5;

    public function handle(Request $request, Closure $next): Response
    {
        return (ProxySignIn::enabled() ? $this->follow($request) : null) ?? $next($request);
    }

    private function follow(Request $request): ?Response
    {
        $guard = Auth::guard('member');
        assert($guard instanceof SessionGuard);

        // The proxy signs a member in everywhere, and these pages turn a signed-in one away.
        if ($request->routeIs(self::RECOVERY_ROUTES)) {
            $guard->actAsGuest();
            $request->attributes->set(self::RECOVERING, true);

            return null;
        }

        $session = $request->session();
        // Read first: a login that is found ended takes the whole session with it.
        $said = array_filter($session->only(['status', 'error']));
        $address = ProxySignIn::address($request);
        $person = $address === null ? null : hash('sha256', $address);

        $member = $guard->user();
        if ($member !== null) {
            $before = $session->get(self::SESSION_KEY);
            if ($before === $person) {
                return null;
            }

            if ($person === null) {
                $this->keepShut($request, $guard);

                return null;
            }

            // A login by password, or one from before the setting was turned on, is taken as this person's unless the address is another member's.
            $owner = $before === null ? VouchedAddress::member($address) : null;
            if ($before === null && ($owner === null || $owner->is($member))) {
                $session->put(self::SESSION_KEY, $person);

                return null;
            }

            $guard->logout();
            $session->invalidate();
            $session->regenerateToken();
            $said = [];
        }

        // Only for a page: the requests one page makes at once would each begin a login of their own.
        if ($address === null || ! $request->isMethod('GET') || ! StartSession::isPageNavigation($request)) {
            return null;
        }

        $owner = VouchedAddress::member($address);
        if ($owner === null || $owner->is_login_rejected) {
            $request->attributes->set(ProxySignIn::REFUSED, $owner === null ? ProxySignIn::UNKNOWN : ProxySignIn::STOPPED);

            return null;
        }

        if (! $this->signIn($request, $guard, $owner, (string) $person) || ! $request->routeIs('login')) {
            return null;
        }
        foreach ($said as $key => $message) {
            $session->flash($key, $message);
        }

        return redirect()->intended(route('home'));
    }

    /**
     * The proxy names nobody: the session alone opens nothing, and goes on once it names the person again. A login
     * ended here would take with it what the page's other requests are sending.
     */
    private function keepShut(Request $request, SessionGuard $guard): void
    {
        $guard->actAsGuest();
        if ($request->attributes->has(ProxySignIn::UNSURE)) {
            App::setLocale(SetLocale::browserLocale($request));

            throw new ServiceUnavailableHttpException(self::RETRY_AFTER_SECONDS, __('Who you are could not be confirmed just now. Please try again in a moment.'));
        }
    }

    /** False where nothing can be written, so that the member reads this page and no login begins. */
    private function signIn(Request $request, SessionGuard $guard, Member $member, string $person): bool
    {
        if (ReadOnlySite::declared()) {
            $guard->setUser($member);

            return false;
        }

        $request->attributes->set(self::SIGNING_IN, true);
        $begun = ReadOnlySite::skip(function () use ($guard, $member): bool {
            $guard->login($member);

            return true;
        }, false);
        $request->attributes->remove(self::SIGNING_IN);
        if (! $begun) {
            $guard->setUser($member);

            return false;
        }

        // What a half-finished sign-in by password left.
        $request->session()->forget(['login.id', TwoFactorLoginRequest::GENERATION, PasskeyChallenge::SLOT, PasskeyChallenge::OPTIONS_SLOT]);
        $request->session()->put(self::SESSION_KEY, $person);
        // As the login page does: whoever signed in here before leaves the browser's history unreadable.
        Inertia::clearHistory();

        return true;
    }
}
