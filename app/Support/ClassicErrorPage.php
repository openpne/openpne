<?php

declare(strict_types=1);

namespace App\Support;

use App\Auth\Reauth\ReauthTargetGone;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * OpenPNE 3 `default/error`: 403/404/419 render inside the Classic shell, and so does the 409 of a
 * page drawn for another member, which OpenPNE 3 did not have. The 500 and 503 views keep
 * the plain page (errors/plain.blade.php) that reads no settings, because the shell reads the
 * database, which is what tends to be broken.
 */
final class ClassicErrorPage
{
    private const STATUSES = [403, 404, 419];

    /**
     * The Classic rendering of $e, or null when this request does not get one — in which case the
     * framework's own error response stands (JSON clients, the admin panel, the Modern surface).
     */
    public static function render(Request $request, HttpExceptionInterface $e): ?Response
    {
        // A route middleware's abort (the feature gate, a binding) runs before HandleInertiaRequests, so the handoff is repeated here.
        if (($handoff = ClassicOnlyHandoff::for($request)) !== null) {
            return $handoff;
        }

        $status = $e->getStatusCode();

        // Only routes in the web group get the shell: a system route never ran the session/locale
        // middleware, and this check precedes the surface read so it queries no settings either.
        $route = $request->route();
        $isWebRoute = $route instanceof Route
            && in_array('web', $route->gatherMiddleware(), true);

        if (! $isWebRoute
            || ! (in_array($status, self::STATUSES, true) || $e instanceof PageOfAnotherMember)
            || $request->expectsJson()
            || AdminRealm::matches($request)
            || SurfaceResolver::forError($request) !== SurfaceResolver::CLASSIC) {
            return null;
        }

        // The exception's own status and headers carry through: a 419 stays a 419, and headers an
        // abort() attached (Allow, Retry-After) are part of the error, not of the rendering.
        return response()->view('errors.classic', [
            'status' => $status,
            'gone' => $e instanceof ReauthTargetGone,
            'refusal' => $e instanceof PageOfAnotherMember ? $e->getMessage() : null,
        ], $status, $e->getHeaders());
    }

    /**
     * A concrete response for $e: {@see render}, else whatever the framework would have rendered.
     * For a caller that produces the error itself rather than throwing it — `Route::fallback()`,
     * which exists so that an unmatched URL is an ordinary routed request (session, locale,
     * response headers) instead of a router-level 404 that has none of them.
     */
    public static function respond(Request $request, HttpExceptionInterface $e): Response
    {
        return self::render($request, $e) ?? app(ExceptionHandler::class)->render($request, $e);
    }
}
