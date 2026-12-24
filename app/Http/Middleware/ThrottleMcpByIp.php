<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\AtomicCounter;
use App\Support\ThrottleAddress;
use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Spelled out rather than `throttle:` because the framework's ThrottleRequests sorts below
 * Authenticate in the priority list and would run only once a credential is accepted. Keyed by IP
 * alone under `openpne.throttle.<bucket>_ip`, so behind a proxy TRUSTED_PROXIES must be set.
 */
class ThrottleMcpByIp
{
    private const DECAY_SECONDS = 60;

    public function handle(Request $request, Closure $next, string $bucket = 'mcp'): Response
    {
        $perMinute = max(0, (int) config("openpne.throttle.{$bucket}_ip"));

        if ($perMinute === 0) {
            return $next($request);
        }

        $key = "{$bucket}-ip|".ThrottleAddress::of($request);

        $retryAfter = AtomicCounter::spend($key, $perMinute, self::DECAY_SECONDS);

        if ($retryAfter > 0) {
            // The framework's own 429, so the security log's throttle observability and the
            // Retry-After contract are the ones every other limited route already answers with.
            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => $retryAfter,
                'X-RateLimit-Limit' => $perMinute,
                'X-RateLimit-Remaining' => 0,
                'X-RateLimit-Reset' => now()->addSeconds($retryAfter)->getTimestamp(),
            ]);
        }

        return $next($request);
    }
}
