<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\ReadOnlySite;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class RefuseWritesWhileReadOnly
{
    private const RETRY_AFTER_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        if (ReadOnlySite::declared() && ! ReadOnlySite::reads($request)) {
            throw new ServiceUnavailableHttpException(self::RETRY_AFTER_SECONDS, __('Nothing can be written just now.'), headers: [ReadOnlySite::HEADER => '1']);
        }

        return $next($request);
    }
}
