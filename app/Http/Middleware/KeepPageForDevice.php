<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\NullSessionHandler;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page a device asks for to keep, not one a member looks at (docs/internals/offline.md): nothing is marked read,
 * and the session is not written, as a hundred such requests would write over what the member does meanwhile.
 */
final class KeepPageForDevice
{
    public const string HEADER = 'X-Openpne-Keep';

    public static function asked(): bool
    {
        return app()->bound('request') && request()->headers->has(self::HEADER);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (self::asked() && $request->isMethod('GET') && $request->hasSession()) {
            $request->session()->setHandler(new NullSessionHandler);
        }

        return $next($request);
    }
}
