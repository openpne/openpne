<?php

declare(strict_types=1);

namespace App\Queue;

use Closure;
use Illuminate\Contracts\Database\LostConnectionDetector;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\Queue;
use Throwable;

/** Where the jobs queued for a large audience are stored (docs/internals/notifications.md, "Broadcast fan-out"). */
final class JobTable
{
    /**
     * Runs $enqueue, which does nothing but queue jobs, so that its rows in the job table are committed
     * together. Any other queue has no commit to share, and `sync` or `deferred` would hold the
     * transaction open while it sends.
     *
     * A connection lost on the way took every row with it, and inside a transaction the framework does
     * not reconnect, so $enqueue is run once more: a broadcast that failed here would leave out the
     * members still to come, or be retried from its first and tell some of them twice.
     */
    public static function commitTogether(Closure $enqueue): void
    {
        $queue = Queue::connection();

        if ($queue instanceof DatabaseQueue) {
            $database = $queue->getDatabase();
            $level = $database->transactionLevel();

            try {
                $database->transaction(fn () => $enqueue());
            } catch (Throwable $e) {
                // Another level means that a transaction around this one is gone as well, which is not this one's to redo.
                if (! app(LostConnectionDetector::class)->causedByLostConnection($e) || $database->transactionLevel() !== $level) {
                    throw $e;
                }

                $database->transaction(fn () => $enqueue());
            }

            return;
        }

        $enqueue();
    }
}
