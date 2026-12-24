<?php

declare(strict_types=1);

namespace App\Queue;

use Closure;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Defer\DeferredCallbackCollection;

use function Illuminate\Support\defer;

/**
 * The framework's deferred queue, except that what asks another server for something, a mail, a push or a
 * link card, is stored and done by one process at a time ({@see StoredDeliveries}): each request doing its own
 * would leave no process to open a page with once that server is slow. A {@see Broadcast} steps behind the
 * request's other jobs as well, which would otherwise wait for it (docs/internals/runtime.md, "Queue").
 */
class DeferredQueue extends SyncQueue
{
    private bool $broadcasting = false;

    /** @var list<SendQueuedNotifications>|null */
    private ?array $held = null;

    public function push($job, $data = '', $queue = null)
    {
        if ($this->broadcasting && $job instanceof SendQueuedNotifications) {
            if ($this->held === null) {
                app(StoredDeliveries::class)->storeBroadcast([$job]);
            } else {
                $this->held[] = $job;
            }

            return null;
        }

        if (StoredDeliveries::takes($job)) {
            return defer(function () use ($job): void {
                app(StoredDeliveries::class)->storeSingle($job);
                $this->sendLast();
            });
        }

        $run = fn () => parent::push($job, $data, $queue);

        if (! $job instanceof Broadcast) {
            return defer($run);
        }

        // What a deferred callback defers runs once every callback already waiting has.
        return defer(fn () => defer(function () use ($run): void {
            $this->broadcasting = true;

            try {
                $run();
            } finally {
                $this->broadcasting = false;
                $this->sendLast();
            }
        }));
    }

    /**
     * Once nothing else of the request is left to run: whoever sends may be at it for minutes. Under one name, so
     * that it is asked for once however many things are stored.
     */
    private function sendLast(): void
    {
        defer(function (): void {
            // Itself is still counted while it runs.
            if (count(app(DeferredCallbackCollection::class)) > 1) {
                $this->sendLast();

                return;
            }

            app(StoredDeliveries::class)->send();
        }, StoredDeliveries::class);
    }

    /** Runs $enqueue, and stores what a broadcast queues in it many at a time. */
    public function together(Closure $enqueue): void
    {
        if (! $this->broadcasting) {
            $enqueue();

            return;
        }

        $this->held = [];

        try {
            $enqueue();
            app(StoredDeliveries::class)->storeBroadcast($this->held);
        } finally {
            $this->held = null;
        }
    }
}
