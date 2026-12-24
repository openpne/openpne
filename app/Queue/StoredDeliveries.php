<?php

declare(strict_types=1);

namespace App\Queue;

use App\Database\SingleStatement;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NotificationChannels\WebPush\WebPushChannel;

/**
 * The mails and pushes of the broadcasts of a host without a worker: kept in the job table and sent by one
 * PHP process at a time, so that however many members post, the others are left to answer pages
 * (docs/internals/runtime.md, "Queue").
 */
final class StoredDeliveries
{
    /**
     * Names of their own: a site that once ran on `database` may still hold old jobs in the default queue.
     * In the order of the alphabet, which `isWaiting()` reads them in, what is sent first comes first.
     */
    private const PUSHES = 'deferred-device';

    private const MAILS = 'deferred-mail';

    /** Six columns a row, and SQLite before 3.32 takes 999 bound parameters in one statement. */
    private const ROWS_PER_INSERT = 100;

    /** Longer than a slow mail server takes for one mail, as the lock is renewed between two and a second process would send it again. */
    private const LOCK_SECONDS = 300;

    private const RENEW_AFTER_SECONDS = 15;

    /** Counted by the runs, as a worker does: a mail server that is down for a moment gets another try. */
    private const TRIES = 3;

    private const BACKOFF_SECONDS = 60;

    /** @param  list<SendQueuedNotifications>  $jobs */
    public function store(array $jobs): void
    {
        foreach (array_chunk($jobs, self::ROWS_PER_INSERT) as $some) {
            self::renewTimeLimit();
            [$pushes, $mails] = collect($some)->partition(fn (SendQueuedNotifications $job): bool => $job->channels === [WebPushChannel::class]);

            foreach ([self::PUSHES => $pushes, self::MAILS => $mails] as $queue => $of) {
                if ($of->isNotEmpty()) {
                    SingleStatement::redo($this->queue()->getDatabase(), fn () => $this->queue()->bulk($of->values()->all(), '', $queue));
                }
            }
        }
    }

    /** Sends what is stored until nothing is left, unless another process is at it. */
    public function send(): void
    {
        $lock = Cache::lock('deferred-deliveries', self::LOCK_SECONDS);
        if (! $lock->get()) {
            return;
        }

        $renewed = time();
        $stored = null;
        $options = new WorkerOptions(backoff: self::BACKOFF_SECONDS, maxTries: self::TRIES);

        try {
            // An update of the site closes it first, and then changes the code and the tables under this process.
            while (! app()->isDownForMaintenance() && ! self::isShortOfMemory()) {
                if (time() - $renewed >= self::RENEW_AFTER_SECONDS) {
                    if (! $lock->refresh(self::LOCK_SECONDS)) {
                        return;
                    }
                    $renewed = time();
                }

                // Asked for each time: the push of a later post goes ahead of the mails of an earlier one.
                $job = $this->queue()->pop(self::PUSHES) ?? $this->queue()->pop(self::MAILS);
                if ($job === null) {
                    return;
                }

                // Most likely another post: what this process remembers of the settings may have been changed since.
                if ($stored !== null && $stored !== $job->payload()['createdAt']) {
                    app()->forgetScopedInstances();
                }
                $stored = $job->payload()['createdAt'];

                self::renewTimeLimit();
                // Reported here; the worker has put the job back for another try by the time it throws.
                rescue(fn () => app('queue.worker')->process('database', $job, $options));
            }
        } finally {
            $lock->release();
        }
    }

    /** Sends what a process that was stopped, or a mail server that was down, left behind. */
    public function resume(): void
    {
        if ($this->isWaiting()) {
            $this->send();
        }
    }

    /**
     * Whether something is due and nobody is at it, told from one row: whoever sends takes the first one,
     * so while somebody does, that one is taken. Ordered as the index on `queue` is.
     */
    private function isWaiting(): bool
    {
        $config = config('queue.connections.database');
        $oldest = DB::connection($config['connection'])->table($config['table'])
            ->whereIn('queue', [self::PUSHES, self::MAILS])
            ->where('available_at', '<=', now()->getTimestamp())
            ->orderBy('queue')
            ->orderBy('id')
            ->first(['reserved_at']);

        return $oldest !== null && ($oldest->reserved_at === null || $oldest->reserved_at <= now()->getTimestamp() - $config['retry_after']);
    }

    public function queue(): DatabaseQueue
    {
        $queue = Queue::connection('database');
        assert($queue instanceof DatabaseQueue);

        return $queue;
    }

    /** On one limit for the whole broadcast its last recipients, the same members every time, would be left out. */
    public static function renewTimeLimit(): void
    {
        $limit = (int) ini_get('max_execution_time');

        if ($limit > 0 && function_exists('set_time_limit')) {
            set_time_limit($limit);
        }
    }

    /** What is left is sent after a later request, in a process that starts afresh. */
    private static function isShortOfMemory(): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit > 0 && memory_get_usage() > $limit * 0.75;
    }
}
