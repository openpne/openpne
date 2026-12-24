<?php

declare(strict_types=1);

namespace App\Queue;

use Closure;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\SyncQueue;

use function Illuminate\Support\defer;

/**
 * The framework's deferred queue, except for the notifications queued by a job already running after the
 * response. The framework holds each until that job ends, and a broadcast to many members filled the
 * process's memory before the first was sent. Those of a {@see Broadcast} are stored and sent by one process
 * at a time ({@see StoredDeliveries}), and any other is sent there and then. A broadcast steps behind the
 * request's other jobs as well, which would otherwise wait for it (docs/internals/runtime.md, "Queue").
 */
class DeferredQueue extends SyncQueue
{
    private bool $running = false;

    private bool $broadcasting = false;

    /** @var list<SendQueuedNotifications>|null */
    private ?array $held = null;

    public function push($job, $data = '', $queue = null)
    {
        if ($this->broadcasting && $job instanceof SendQueuedNotifications) {
            if ($this->held === null) {
                app(StoredDeliveries::class)->store([$job]);
            } else {
                $this->held[] = $job;
            }

            return null;
        }

        if ($this->running && $job instanceof SendQueuedNotifications) {
            StoredDeliveries::renewTimeLimit();

            // As for a deferred job: a failure is reported and costs this one delivery.
            return rescue(fn () => parent::push($job, $data, $queue));
        }

        $run = function () use ($job, $data, $queue): void {
            $this->running = true;
            $this->broadcasting = $job instanceof Broadcast;

            try {
                parent::push($job, $data, $queue);
            } finally {
                $this->running = $this->broadcasting = false;
            }
        };

        if (! $job instanceof Broadcast) {
            return defer($run);
        }

        // What a deferred callback defers runs once every callback already waiting has.
        return defer(fn () => defer(function () use ($run): void {
            try {
                $run();
            } finally {
                defer(fn () => app(StoredDeliveries::class)->send(), StoredDeliveries::class);
            }
        }));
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
            app(StoredDeliveries::class)->store($this->held);
        } finally {
            $this->held = null;
        }
    }
}
