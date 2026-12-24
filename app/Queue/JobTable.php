<?php

declare(strict_types=1);

namespace App\Queue;

use Closure;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Queue;

/** Where the jobs queued for a large audience are stored (docs/internals/notifications.md, "Broadcast fan-out"). */
final class JobTable
{
    /**
     * Runs $enqueue, which does nothing but queue jobs, so that its rows in the job table are committed
     * together. Any other queue has no commit to share, and `sync` or `deferred` would hold the
     * transaction open while it sends.
     */
    public static function commitTogether(Closure $enqueue): void
    {
        $queue = Queue::connection();

        if ($queue instanceof DatabaseQueue) {
            $queue->getDatabase()->transaction(fn () => $enqueue());

            return;
        }

        $enqueue();
    }
}
