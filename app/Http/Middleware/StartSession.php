<?php

namespace App\Http\Middleware;

use App\Session\GuestFlashLimit;
use App\Session\MemberSessionLifetime;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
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

    /** What a request that stored nothing leaves: the token, and the address Filament gives a session's notifications. */
    private const IN_EVERY_SESSION = ['_token', '_flash.old', '_flash.new', 'filament.notifications.mailbox'];

    /** How long an answer to the browser may be on its way after a sign-in. */
    private const LEFT_SECONDS = 300;

    /** How long a request sent before a sign-in may wait for a PHP process, which is when its own clock starts. */
    private const QUEUED_SECONDS = 10;

    private ?Request $request = null;

    /**
     * The framework calls storeCurrentUrl once the response exists but does not hand it over; it is
     * kept on the request so the store can ask what was answered.
     */
    protected function handleStatefulRequest(Request $request, $session, Closure $next)
    {
        $this->request = $request;

        try {
            return parent::handleStatefulRequest($request, $session, function (Request $request) use ($next) {
                $response = $next($request);
                $request->attributes->set(self::RESPONSE, $response);

                return $response;
            });
        } finally {
            $this->request = null;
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
        if ($this->request !== null) {
            $this->rememberLeftSession($this->request, $session);
        }

        if ($this->request !== null
            && ($this->isStrangersNotFound($this->request, $response, $session) || $this->cameFromLeftSession($this->request, $session))) {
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

        parent::saveSession($request);
    }

    /** Notes when a member left a session, by signing in or confirming who they are, for the answers still on their way. */
    private function rememberLeftSession(Request $request, Session $session): void
    {
        $sent = $request->cookies->get($session->getName());

        if (is_string($sent) && $sent !== $session->getId() && Auth::guard('member')->check()) {
            rescue(fn () => Cache::put(self::leftKey($sent), now()->getTimestamp(), self::LEFT_SECONDS));
        }
    }

    /**
     * A request that is no page and was sent before the sign-in, answered after it: its cookie would put the
     * browser back in the session it left, and sign the member out (docs/internals/sessions.md, "An answer that
     * comes after the sign-in").
     */
    private function cameFromLeftSession(Request $request, Session $session): bool
    {
        if ($request->cookies->get($session->getName()) !== $session->getId()
            || (self::isPageNavigation($request) && ! $request->prefetch())
            || Auth::guard('member')->check()) {
            return false;
        }

        $left = rescue(fn (): mixed => Cache::get(self::leftKey($session->getId())));

        return $left !== null && (int) $request->server('REQUEST_TIME') <= (int) $left + self::QUEUED_SECONDS;
    }

    private static function leftKey(string $id): string
    {
        return 'session-left:'.hash('sha256', $id);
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

    public static function isPageNavigation(Request $request): bool
    {
        return match ($request->headers->get('Sec-Fetch-Dest')) {
            null => ! $request->ajax(),  // predates Fetch Metadata: the framework's rule stands
            'document' => true,          // ordinary navigation
            // A client-side visit swaps the page itself, so its URL is where the visitor now is —
            // even though it is an XHR (Inertia's client sends X-Requested-With with X-Inertia).
            'empty' => $request->hasHeader('X-Inertia') || $request->hasHeader('X-Livewire-Navigate'),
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
