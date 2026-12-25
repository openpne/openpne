<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Database\TimesToUtc;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * This code writes times in UTC. Until `migrate` has moved the stored ones there, a row written by a
 * request would be moved with them, a second time, so a site whose files were updated without
 * maintenance mode answers 503 until the migration has run (docs/internals/runtime.md, "Site timezone").
 */
class WaitForTimesInUtc
{
    private const RETRY_AFTER_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        if (! TimesToUtc::movedForRequests()) {
            throw new ServiceUnavailableHttpException(self::RETRY_AFTER_SECONDS, 'The update is not finished: `php artisan migrate` has not run yet.');
        }

        return $next($request);
    }
}
