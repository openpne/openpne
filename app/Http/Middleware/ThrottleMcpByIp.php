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
 *
 * On `/mcp` itself only what is refused before the limit per token counts: the members who use one hosted AI all come
 * from its few addresses. Once those are too many the address is refused before the token is read, so that guessing
 * stays bounded.
 */
class ThrottleMcpByIp
{
    /** The request's attribute the limit per token sets, which has the request from there on. */
    public const HAS_TOKEN_LIMIT = 'mcp.has_token_limit';

    private const DECAY_SECONDS = 60;

    public function handle(Request $request, Closure $next, string $bucket = 'mcp'): Response
    {
        $perMinute = max(0, (int) config("openpne.throttle.{$bucket}_ip"));

        if ($perMinute === 0) {
            return $next($request);
        }

        $key = "{$bucket}-ip|".ThrottleAddress::of($request);

        if ($bucket !== 'mcp') {
            $this->refuseAfter(AtomicCounter::spend($key, $perMinute, self::DECAY_SECONDS), $perMinute);

            return $next($request);
        }

        $this->refuseAfter(AtomicCounter::wait($key, $perMinute), $perMinute);
        $response = $next($request);
        // A fault of the site's own is no refusal, and would shut out the address after it is over.
        if (! $request->attributes->has(self::HAS_TOKEN_LIMIT) && $response->getStatusCode() < 500) {
            // Requests in parallel pass the look above together; their answers are held to the figure here.
            $this->refuseAfter(AtomicCounter::spend($key, $perMinute, self::DECAY_SECONDS), $perMinute);
        }

        return $response;
    }

    private function refuseAfter(int $seconds, int $perMinute): void
    {
        if ($seconds > 0) {
            // The framework's own 429, so the security log's throttle observability and the
            // Retry-After contract are the ones every other limited route already answers with.
            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => $seconds,
                'X-RateLimit-Limit' => $perMinute,
                'X-RateLimit-Remaining' => 0,
                'X-RateLimit-Reset' => now()->addSeconds($seconds)->getTimestamp(),
            ]);
        }
    }
}
