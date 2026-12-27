<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Says of each page whom it was made for, so that a device that keeps pages (docs/internals/offline.md) notices
 * another member, or that nobody is signed in any more, whatever look the page has.
 *
 * And: a page a device asks for to keep, not one a member looks at (docs/internals/offline.md): nothing is marked read,
 * and the session is not written, as a hundred such requests would write over what the member does meanwhile.
 */
final class KeepPageForDevice
{
    public const string HEADER = 'X-Openpne-Keep';

    public const string MEMBER = 'X-Openpne-Member';

    public static function asked(): bool
    {
        return app()->bound('request') && request()->headers->has(self::HEADER);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (self::asked() && $request->isMethod('GET') && $request->hasSession()) {
            $request->session()->setHandler(new NullSessionHandler);
        }

        $response = $next($request);
        if ($response->headers->has('X-Inertia') || str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
            $response->headers->set(self::MEMBER, (string) (Auth::guard('member')->id() ?? 0));
        }

        return $response;
    }
}
