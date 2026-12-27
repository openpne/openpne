<?php

namespace App\Http\Middleware;

use App\Admin\Look\LookScreen;
use App\Features\GroupTalk\Call\CallSettings;
use App\Support\AdminRealm;
use App\Support\ScriptPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global, so an answer outside the `web` group, such as `/up`, carries them too.
 * `Referrer-Policy` and the CSP are set only when absent so a token screen can tighten them
 * (NoReferrer); what is deliberately not set is in docs/internals/security.md.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        // The look editor alone frames a page of the site: its own preview, which only an administrator can open.
        $preview = $request->is(LookScreen::PREVIEW_PATH);
        $headers->set('X-Frame-Options', $preview ? 'SAMEORIGIN' : 'DENY');

        // No feature needs the camera or geolocation; deny them outright. A call takes the microphone, on whatever page the
        // document was opened, as the visits after it bring no headers of their own.
        $microphone = CallSettings::enabled() && ! AdminRealm::matches($request) ? 'self' : '';
        $headers->set('Permissions-Policy', "camera=(), microphone=({$microphone}), geolocation=()");

        // Isolate the browsing context: the app opens no cross-origin popups, so nothing
        // relies on window.opener, and same-origin blocks opener-based attacks.
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        if (! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', implode('; ', array_filter([
                'frame-ancestors '.($preview ? "'self'" : "'none'"),
                "base-uri 'self'",
                ScriptPolicy::directives($response),
            ])));
        }

        if (! $headers->has('Referrer-Policy')) {
            $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        // symfony/http-foundation sends a 301 or 308 that names no policy with no Cache-Control, and a
        // Set-Cookie alone does not keep a shared cache from storing the response.
        if ($headers->getCookies() !== [] && ! $headers->has('Cache-Control')) {
            $headers->set('Cache-Control', 'no-cache, private');
        }

        if (config('openpne.security.force_https')) {
            // No includeSubDomains: a self-hoster on an apex domain must not have sibling
            // services on other subdomains pinned to HTTPS for a year as a side effect.
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
