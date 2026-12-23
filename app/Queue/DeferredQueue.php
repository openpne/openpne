<?php

declare(strict_types=1);

namespace App\Queue;

use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\SyncQueue;

use function Illuminate\Support\defer;

/**
 * The framework's deferred queue, except that a notification queued by a job already running after the
 * response is sent there and then. The framework holds each one until that job ends, and a broadcast to
 * many members filled the process's memory before the first was sent. A {@see Broadcast} steps behind the
 * request's other jobs instead, which would otherwise wait for its last recipient (docs/internals/runtime.md, "Queue").
 */
class DeferredQueue extends SyncQueue
{
    private bool $running = false;

    public function push($job, $data = '', $queue = null)
    {
        if ($this->running && $job instanceof SendQueuedNotifications) {
            $this->renewTimeLimit();

            // As for a deferred job: a failure is reported and costs this one delivery.
            return rescue(fn () => parent::push($job, $data, $queue));
        }

        $run = function () use ($job, $data, $queue): void {
            $this->running = true;

            try {
                parent::push($job, $data, $queue);
            } finally {
                $this->running = false;
            }
        };

        // What a deferred callback defers runs once every callback already waiting has.
        return defer($job instanceof Broadcast ? fn () => defer($run) : $run);
    }

    /**
     * On one limit for the whole broadcast its last recipients, the same members every time, would be
     * left out.
     */
    private function renewTimeLimit(): void
    {
        $limit = (int) ini_get('max_execution_time');

        if ($limit > 0 && function_exists('set_time_limit')) {
            set_time_limit($limit);
        }
    }
}
