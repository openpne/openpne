<?php

declare(strict_types=1);

namespace App\Queue;

use App\Database\SingleStatement;
use App\Jobs\DeliverAiCall;
use App\Jobs\FetchLinkCard;
use App\Support\ReadOnlySite;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NotificationChannels\WebPush\WebPushChannel;

/**
 * What a host without a worker sends to other servers, kept in the job table and done by one PHP process at
 * a time for the mails and pushes and one for the link cards. However many members post, and however long a
 * mail server or a linked site takes to answer, the other processes are left to answer pages
 * (docs/internals/runtime.md, "Queue").
 */
final class StoredDeliveries
{
    /**
     * Names of their own: a site that once ran on `database` may still hold old jobs in the default queue.
     * In the order of the alphabet, which `isWaiting()` reads them in, what is sent first comes first.
     */
    private const SINGLES = 'deferred-1-single';

    private const PUSHES = 'deferred-2-push';

    private const MAILS = 'deferred-3-mail';

    private const LINK_CARDS = 'deferred-link-card';

    private const AI_CALLS = 'deferred-ai-call';

    /** Each has a process of its own, which holds the lock of that name. */
    private const CALLS = 'deferred-ai-calls';

    private const CARDS = 'deferred-link-cards';

    private const DELIVERIES = 'deferred-deliveries';

    private const LANES = [
        self::CALLS => [self::AI_CALLS],
        self::CARDS => [self::LINK_CARDS],
        self::DELIVERIES => [self::SINGLES, self::PUSHES, self::MAILS],
    ];

    /** Six columns a row, and SQLite before 3.32 takes 999 bound parameters in one statement. */
    private const ROWS_PER_INSERT = 100;

    /** Longer than a slow mail server takes for one mail, as the lock is renewed between two and a second process would send it again. */
    private const LOCK_SECONDS = 300;

    private const RENEW_AFTER_SECONDS = 15;

    /** Counted by the runs, as a worker does: a mail server that is down for a moment gets another try. */
    private const TRIES = 3;

    private const BACKOFF_SECONDS = 60;

    /**
     * How long a request goes on sending where the member waits for it ({@see holdsTheAnswer()}): what it stored itself, well
     * under the 30 or 40 seconds after which such a host stops it, and what others left.
     */
    private const HELD_SECONDS = 15;

    private const HELD_SECONDS_FOR_OTHERS = 3;

    /** On the request: when it began to send. */
    private const BEGAN = 'deliveries_began';

    /** On the request: that it sent the one delivery that goes after its time. */
    private const ENDED = 'deliveries_ended';

    private int $heldSeconds = self::HELD_SECONDS;

    /** Whether the job asks another server for something, and so may take as long as that one likes. */
    public static function takes(mixed $job): bool
    {
        return $job instanceof FetchLinkCard
            || $job instanceof DeliverAiCall
            || ($job instanceof SendQueuedNotifications && array_intersect($job->channels, ['mail', WebPushChannel::class]) !== []);
    }

    /** Ahead of what a broadcast stored: a password reset does not wait for a thousand mails about a post. */
    public function storeSingle(DeliverAiCall|FetchLinkCard|SendQueuedNotifications $job): void
    {
        if ($job instanceof SendQueuedNotifications) {
            // Nobody would come back for it: this process sends what is due and ends.
            $job->delay = null;
        }

        $this->insert([$job], match (true) {
            $job instanceof FetchLinkCard => self::LINK_CARDS,
            $job instanceof DeliverAiCall => self::AI_CALLS,
            default => self::SINGLES,
        });
    }

    /** @param  list<SendQueuedNotifications>  $jobs */
    public function storeBroadcast(array $jobs): void
    {
        foreach (array_chunk($jobs, self::ROWS_PER_INSERT) as $some) {
            self::renewTimeLimit();
            [$pushes, $mails] = collect($some)->partition(fn (SendQueuedNotifications $job): bool => $job->channels === [WebPushChannel::class]);
            $this->insert($pushes->values()->all(), self::PUSHES);
            $this->insert($mails->values()->all(), self::MAILS);
        }
    }

    /** @param  list<DeliverAiCall|FetchLinkCard|SendQueuedNotifications>  $jobs */
    private function insert(array $jobs, string $queue): void
    {
        if ($jobs !== []) {
            SingleStatement::redo($this->queue()->getDatabase(), fn () => $this->queue()->bulk($jobs, '', $queue));
        }
    }

    /** Sends what is stored until nothing is left, leaving out what another process is at. */
    public function send(): void
    {
        $this->sendUrgent();
        // Before the mails: whoever takes those about a post may be at it for minutes.
        $this->empty(self::CARDS, self::LANES[self::CARDS]);
        $this->empty(self::DELIVERIES, self::LANES[self::DELIVERIES]);
    }

    /** Somebody waits for these: a password reset first, as the calls may be to several receivers that take five seconds each. */
    private function sendUrgent(): void
    {
        $this->empty(self::DELIVERIES, [self::SINGLES]);
        $this->empty(self::CALLS, self::LANES[self::CALLS]);
    }

    /** @param  non-empty-list<string>  $queues  of that lane */
    private function empty(string $lane, array $queues): void
    {
        // Again when something came between the last look and the lock's release: its own process found the lock taken.
        while (($queues = $this->stillSent($queues)) !== [] && $this->isWaiting([$lane => $queues]) && $this->work($lane, $queues));
    }

    /**
     * False when another process is at it, or this one had to stop.
     *
     * @param  non-empty-list<string>  $queues
     */
    private function work(string $lane, array $queues): bool
    {
        $lock = Cache::lock($lane, self::LOCK_SECONDS);
        if (! $lock->get()) {
            return false;
        }

        if (! request()->attributes->has(self::BEGAN)) {
            request()->attributes->set(self::BEGAN, now());
        }
        $renewed = time();
        $stored = null;
        $options = new WorkerOptions(backoff: self::BACKOFF_SECONDS, maxTries: self::TRIES);

        try {
            // An update of the site closes it first, and then changes the code and the tables under this process.
            while (! app()->isDownForMaintenance() && ! ReadOnlySite::declared() && ! self::isShortOfMemory()) {
                if (time() - $renewed >= self::RENEW_AFTER_SECONDS) {
                    if (! $lock->refresh(self::LOCK_SECONDS)) {
                        return false;
                    }
                    $renewed = time();
                }

                $isLast = $this->isTimeUp();
                $job = $this->next($this->stillSent($queues));
                if ($job === null) {
                    return true;
                }

                // Most likely another post: what this process remembers of the settings may have been changed since.
                if ($stored !== null && $stored !== $job->payload()['createdAt']) {
                    app()->forgetScopedInstances();
                }
                $stored = $job->payload()['createdAt'];

                self::renewTimeLimit();
                // Reported here; the worker has put the job back for another try by the time it throws. Not as `database`: after
                // a job of any other connection the framework runs what is deferred, and this runs among that itself.
                rescue(fn () => app('queue.worker')->process('deferred', $job, $options));

                if ($isLast) {
                    request()->attributes->set(self::ENDED, true);
                }
            }

            return false;
        } finally {
            $lock->release();
        }
    }

    /**
     * Asked for each time: the push of a later post goes ahead of the mails of an earlier one.
     *
     * @param  list<string>  $queues
     */
    private function next(array $queues): ?Job
    {
        foreach ($queues as $queue) {
            if (($job = $this->queue()->pop($queue)) !== null) {
                return $job;
            }
        }

        return null;
    }

    /**
     * Sends what a process that was stopped, or a mail server that was down, left behind. Asked after every
     * request, so not of the link cards: those go with the next one, and a page that shows the link asks again.
     */
    public function resume(): void
    {
        $this->heldSeconds = self::HELD_SECONDS_FOR_OTHERS;
        // One question for both, as every request asks it.
        if ($this->isWaiting([self::CALLS => self::LANES[self::CALLS], self::DELIVERIES => self::LANES[self::DELIVERIES]])) {
            $this->sendUrgent();
            $this->empty(self::DELIVERIES, self::LANES[self::DELIVERIES]);
        }
    }

    /**
     * PHP run as FastCGI by the web server itself (Apache's mod_fcgid), not by PHP-FPM or LiteSpeed: it has no way to
     * end the answer before the process is done, and the server keeps a short one back until then, its length declared or not.
     */
    private static function holdsTheAnswer(): bool
    {
        return request()->server('FCGI_ROLE') !== null
            && ! function_exists('fastcgi_finish_request')
            && ! function_exists('litespeed_finish_request');
    }

    private function isTimeUp(): bool
    {
        $began = request()->attributes->get(self::BEGAN);

        return $began !== null && self::holdsTheAnswer() && $began->diffInSeconds(now()) >= $this->heldSeconds;
    }

    /**
     * Once the time of a request that the member waits for is up, one that goes to one member still does: whoever asked for a
     * password reset during the last delivery found the lock taken, and no other request may come. Not more, as they can be many too.
     *
     * @param  list<string>  $queues
     * @return list<string>
     */
    private function stillSent(array $queues): array
    {
        return match (true) {
            request()->attributes->has(self::ENDED) => [],
            $this->isTimeUp() => array_values(array_intersect($queues, [self::SINGLES])),
            default => $queues,
        };
    }

    /**
     * Whether in one of the lanes something is due and nobody is at it, told from one row each: whoever sends takes the first
     * one, so while somebody does, that one is taken. Ordered as the index on `queue` is.
     *
     * @param  non-empty-array<string, non-empty-list<string>>  $lanes
     */
    private function isWaiting(array $lanes): bool
    {
        $config = config('queue.connections.database');
        $connection = DB::connection($config['connection']);
        $oldest = array_map(fn (string $lane, array $queues) => $connection->query()->fromSub(
            $connection->table($config['table'])
                ->whereIn('queue', $queues)
                ->where('available_at', '<=', now()->getTimestamp())
                ->orderBy('queue')
                ->orderBy('id')
                ->limit(1)
                ->select(['queue', 'reserved_at']),
            str_replace('-', '_', $lane),
        ), array_keys($lanes), $lanes);

        return array_reduce(array_slice($oldest, 1), fn ($all, $one) => $all->unionAll($one), $oldest[0])->get()
            ->contains(fn (object $job): bool => $job->reserved_at === null || $job->reserved_at <= now()->getTimestamp() - $config['retry_after']);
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
