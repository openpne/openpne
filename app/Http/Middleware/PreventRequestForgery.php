<?php

namespace App\Http\Middleware;

use App\Session\MemberSessionLifetime;
use App\Support\CookiePrefix;
use App\Support\SecurityLog;
use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery as BasePreventRequestForgery;
use Illuminate\Session\TokenMismatchException;
use Symfony\Component\HttpFoundation\Cookie;

class PreventRequestForgery extends BasePreventRequestForgery
{
    public function handle($request, Closure $next)
    {
        try {
            return parent::handle($request, $next);
        } catch (TokenMismatchException $e) {
            SecurityLog::refusal('csrf.refused', [
                'route' => $request->route()?->getName(),
                'origin' => $request->headers->get('Origin'),
                'fetch_site' => $request->headers->get('Sec-Fetch-Site'),
            ]);

            throw $e;
        }
    }

    public static function cookieName(): string
    {
        return CookiePrefix::apply('XSRF-TOKEN');
    }

    /**
     * The language switch also stands on a page drawn for a visitor who was given no session, so it goes by
     * the Origin header where the browser sends no Sec-Fetch-Site (docs/internals/sessions.md, "A 404 for a new visitor").
     */
    protected function hasValidOrigin($request)
    {
        return parent::hasValidOrigin($request)
            || ($request->routeIs('locale.switch')
                && ! $request->headers->has('Sec-Fetch-Site')
                && preg_replace('~^https?://~', '', (string) $request->headers->get('Origin')) === $request->headers->get('Host'));
    }

    /** Lives as long as the session cookie it accompanies (docs/internals/sessions.md, "Lifetimes"). */
    protected function newCookie($request, $config)
    {
        $minutes = MemberSessionLifetime::cookieMinutes($request);
        $cookie = parent::newCookie($request, $minutes === null ? $config : ['lifetime' => $minutes] + $config);

        return new Cookie(
            self::cookieName(),
            $cookie->getValue(),
            $cookie->getExpiresTime(),
            $cookie->getPath(),
            $cookie->getDomain(),
            $cookie->isSecure(),
            $cookie->isHttpOnly(),
            $cookie->isRaw(),
            $cookie->getSameSite(),
            $cookie->isPartitioned(),
        );
    }
}
