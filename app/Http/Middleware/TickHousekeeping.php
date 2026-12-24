<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Queue\StoredDeliveries;
use App\Support\Housekeeping;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the cleanup, and on a host without a worker the deliveries left behind, in terminate(), after the response, and directly: a deferred callback queued
 * here would never run, since the deferred invoker's own terminate() has already passed.
 */
final class TickHousekeeping
{
    public function __construct(private readonly Housekeeping $housekeeping, private readonly StoredDeliveries $deliveries) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        // A guest's request as well: who asked to have a password reset cannot sign in to have the mail sent.
        if (config('queue.default') === 'deferred') {
            rescue(fn () => $this->deliveries->resume());
        }

        // Any authenticated request, whichever guard answered; a guest's would pay the cache read for nothing.
        if ($request->user() === null) {
            return;
        }

        if (! Cache::add('housekeeping:hour', true, now()->addHour())) {
            return;
        }

        if (Cache::add('housekeeping:'.now()->toDateString(), true, now()->addDay())) {
            rescue(fn () => $this->housekeeping->run());
        }

        rescue(fn () => $this->housekeeping->pruneNotifications());
    }
}
