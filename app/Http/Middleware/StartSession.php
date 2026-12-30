<?php

namespace App\Http\Middleware;

use App\Files\VariantUrlSigner;
use App\Listeners\Auth\MarkSignOut;
use App\Session\GuestFlashLimit;
use App\Session\MemberSessionLifetime;
use App\Session\RealmDatabaseSessionHandler;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Session\Store;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records the previous URL only for a page the visitor is on: a navigation request (Fetch Metadata,
 * or the framework's XHR rule without it) answered by a successful HTML or Inertia page
 * (docs/internals/sessions.md). The framework alone records cookie-bearing subresources and drops
 * client-side visits, so redirect()->back() would land on an image or skip a page.
 */
class StartSession extends FrameworkStartSession
{
    private const RESPONSE = 'app.start_session.response';

    private const UNRECORDED = 'app.start_session.unrecorded';

    private const UNSAVED = 'app.start_session.unsaved';

    private const STARTED_WITH = 'app.start_session.started_with';

    /** What a request that stored nothing leaves: the token. */
    private const IN_EVERY_SESSION = ['_token', '_flash.old', '_flash.new'];

    private ?Request $request = null;

    /**
     * The framework calls storeCurrentUrl once the response exists but does not hand it over; it is
     * kept on the request so the store can ask what was answered.
     */
    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        $this->request = $request;

        try {
            return parent::handleStatefulRequest($request, $session, function (Request $request) use ($session, $next) {
                $request->attributes->set(self::STARTED_WITH, $session->all());
                $response = $next($request);
                $request->attributes->set(self::RESPONSE, $response);
                $this->keepOrFinishLogin($request);

                return $response;
            });
        } finally {
            $this->request = null;
        }
    }

    /**
     * A login whose session is gone (ended from another device, or run out) fires no logout. The image
     * cookie it left tells that this browser was signed in (docs/internals/sessions.md, "What the browser keeps").
     */
    private function keepOrFinishLogin(Request $request): void
    {
        if (! self::isPageNavigation($request) || $request->attributes->has(SignInThroughProxy::RECOVERING)) {
            return;
        }

        if (Auth::guard('member')->check()) {
            app(VariantUrlSigner::class)->renew();
        } elseif (VariantUrlSigner::isHeldBy($request)) {
            app(VariantUrlSigner::class)->forget();
            $request->attributes->set(MarkSignOut::ATTRIBUTE, true);
        }
    }

    protected function storeCurrentUrl(Request $request, $session)
    {
        $route = $request->route();
        $response = $request->attributes->get(self::RESPONSE);

        // The framework's own guards, minus the XHR one that isPageNavigation now decides.
        if (! $request->isMethod('GET')
            || ! $route instanceof Route
            || $request->attributes->get(self::UNRECORDED) === true
            || $request->prefetch()
            || $request->isPrecognitive()
            || ! self::isPageNavigation($request)
            || ! $response instanceof Response
            || ! $this->isPage($response)) {
            return;
        }

        $session->setPreviousUrl($request->fullUrl());

        if (method_exists($session, 'setPreviousRoute')) {
            $session->setPreviousRoute($route->getName());
        }
    }

    /** For a screen whose URL carries a secret, which the session store must not keep. */
    public static function keepUrlOut(Request $request): void
    {
        $request->attributes->set(self::UNRECORDED, true);
    }

    /** A signed-in member's cookie outlives the framework's (docs/internals/sessions.md, "Lifetimes"). */
    protected function getCookieExpirationDate()
    {
        $minutes = $this->request === null ? null : MemberSessionLifetime::cookieMinutes($this->request);

        return $minutes === null ? parent::getCookieExpirationDate() : Date::instance(now()->addMinutes($minutes));
    }

    protected function addCookieToResponse(Response $response, Session $session)
    {
        if ($this->request !== null && $this->isStrangersNotFound($this->request, $response, $session)) {
            $this->request->attributes->set(self::UNSAVED, true);
            $config = $this->manager->getSessionConfig();
            $response->headers->removeCookie(PreventRequestForgery::cookieName(), $config['path'] ?: '/', $config['domain']);

            return;
        }

        parent::addCookieToResponse($response, $session);
    }

    protected function saveSession($request)
    {
        if ($request->attributes->get(self::UNSAVED) === true) {
            return;
        }

        if (! Auth::guard('member')->check()) {
            GuestFlashLimit::apply($request->session());
        }
        if (self::isBesideThePage($request)) {
            if ($this->savesOnlyTheTime($request)) {
                return;
            }
            $request->session()->reflash();
        }

        parent::saveSession($request);
    }

    /**
     * Where every request stores the session (another driver than `database`, or an encrypted one), a request beside the
     * page that changed nothing stores what is there by now, for the lifetime alone. Its own copy may hold a flash that
     * a page has used up meanwhile, or lack one that a form has left.
     */
    private function savesOnlyTheTime(Request $request): bool
    {
        $session = $request->session();
        if ($request->isPrecognitive()
            || ! $session instanceof Store
            || ($session->getHandler() instanceof RealmDatabaseSessionHandler && ! config('session.encrypt'))
            || $session->all() != $request->attributes->get(self::STARTED_WITH)) {
            return false;
        }

        $stored = $session->getHandler()->read($session->getId());

        return is_string($stored) && $stored !== '' && $session->getHandler()->write($session->getId(), $stored);
    }

    /**
     * A 404 for a visitor who sent no session cookie, with nothing in the session or on the page that a
     * later request needs (docs/internals/sessions.md, "A 404 for a new visitor").
     */
    private function isStrangersNotFound(Request $request, Response $response, Session $session): bool
    {
        if ($response->getStatusCode() !== Response::HTTP_NOT_FOUND
            || $request->cookies->has($session->getName())
            || Auth::guard('member')->check()
            || array_diff(array_keys(Arr::dot($session->all())), self::IN_EVERY_SESSION) !== []) {
            return false;
        }

        // The language switch is let through by its Origin instead (PreventRequestForgery), which a browser
        // sends as `null` from a no-referrer page.
        $html = (string) $response->getContent();
        $switches = $response->headers->get('Referrer-Policy') === 'no-referrer' ? 0 : substr_count($html, ' data-language-switch>');

        return substr_count($html, 'name="_token"') <= $switches;
    }

    /**
     * A request a page makes in the background, or for a part of it. What is flashed for the next page (the errors of
     * a refused form, "Saved") has to outlive it: it may run between the form's answer and the page that answer leads
     * to (docs/internals/sessions.md, "What is flashed for the next page").
     */
    public static function isBesideThePage(Request $request): bool
    {
        return ! $request->hasHeader('X-Inertia')
            && ($request->ajax()
                || $request->wantsJson()
                // A picture, where the browser sends no Fetch Metadata, as over plain HTTP.
                || str_starts_with((string) $request->headers->get('Accept'), 'image/')
                || ! in_array($request->headers->get('Sec-Fetch-Dest'), [null, 'document', 'empty'], true));
    }

    public static function isPageNavigation(Request $request): bool
    {
        return match ($request->headers->get('Sec-Fetch-Dest')) {
            null => ! $request->ajax(),  // predates Fetch Metadata: the framework's rule stands
            'document' => true,          // ordinary navigation
            // A client-side visit swaps the page itself, so its URL is where the visitor now is —
            // even though it is an XHR (Inertia's client sends X-Requested-With with X-Inertia).
            'empty' => $request->hasHeader('X-Inertia'),
            default => false,            // image, style, script, font, manifest, iframe, …
        };
    }

    /**
     * A successful answer that is HTML, or the JSON an Inertia client-side visit swaps the page for.
     * Status first: an error page is HTML too, on the surface that renders one, and the framework's
     * fallback 404 for an unmatched URL is the same case.
     */
    private function isPage(Response $response): bool
    {
        return $response->isSuccessful()
            && ($response->headers->has('X-Inertia')
                || str_starts_with((string) $response->headers->get('Content-Type'), 'text/html'));
    }
}
