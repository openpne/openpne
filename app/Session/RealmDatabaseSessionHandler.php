<?php

namespace App\Session;

use App\Support\ReadOnlySite;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A row that names a user idles for $memberMinutes, any other row for the framework's minutes
 * (docs/internals/sessions.md, "Lifetimes"). Null $memberMinutes keeps the framework's lifetimes.
 */
class RealmDatabaseSessionHandler extends DatabaseSessionHandler
{
    /** Expired rows one gc removes of each kind; what is left waits for the next. */
    public const GC_ROWS = 5000;

    private const GC_STATEMENT_ROWS = 500;

    /** How far `last_activity` may fall behind a session in use. Longer than the pages' slowest poll, a minute. */
    private const TOUCH_AFTER_SECONDS = 120;

    /** @var array{id: string, data: string, row: object}|null what the last read() found */
    private ?array $read = null;

    public function __construct(
        ConnectionInterface $connection,
        string $table,
        int $minutes,
        ?Container $container = null,
        private readonly ?int $memberMinutes = null,
    ) {
        parent::__construct($connection, $table, $minutes, $container);
    }

    /**
     * The framework counts an expired row as there to update, but a gc before the write, this request's own
     * included, may delete it. Counted as absent, it is looked up again by write(), which inserts if it is gone.
     */
    public function read($sessionId): string|false
    {
        $row = $this->getQuery()->find($sessionId);
        $data = isset($row->payload) && ! $this->expired($row) ? (string) base64_decode($row->payload) : '';
        $this->exists = $data !== '';
        $this->read = $this->exists ? ['id' => $sessionId, 'data' => $data, 'row' => $row] : null;

        return $data;
    }

    /**
     * A request that changed nothing leaves the row alone, but for `last_activity` now and then: the pages
     * open in browsers ask for news all day, and each would write. It never writes the data, so a request begun
     * before another one stored something does not put the old session back over it.
     */
    public function write($sessionId, $data): bool
    {
        if ($this->read === null || $this->read['id'] !== $sessionId || $this->read['data'] !== $data) {
            $this->read = null;

            return (bool) ReadOnlySite::skip(fn () => parent::write($sessionId, $data), true);
        }

        $row = $this->read['row'];
        $about = Arr::except($this->getDefaultPayload($data), 'payload');
        $same = collect($about)->except('last_activity')
            ->every(fn (mixed $value, string $column): bool => (string) $value === (string) ($row->{$column} ?? ''));

        if (! $same || $this->touchAfter($row) <= $about['last_activity'] - (int) $row->last_activity) {
            ReadOnlySite::skip(fn () => $this->performUpdate($sessionId, $about));
        }

        return true;
    }

    /** A tenth of the idle limit at most, or a short one would end while the session is in use. */
    private function touchAfter(object $row): int
    {
        $minutes = $this->memberMinutes !== null && isset($row->user_id) ? $this->memberMinutes : $this->minutes;

        return min(self::TOUCH_AFTER_SECONDS, $minutes * 6);
    }

    protected function expired($session)
    {
        if ($this->memberMinutes === null || ! isset($session->user_id)) {
            return parent::expired($session);
        }

        return isset($session->last_activity)
            && $session->last_activity < Carbon::now()->subMinutes($this->memberMinutes)->getTimestamp();
    }

    public function gc($lifetime): int
    {
        return (int) ReadOnlySite::skip(fn (): int => $this->collect($lifetime), 0);
    }

    private function collect(int $lifetime): int
    {
        if ($this->memberMinutes === null) {
            return parent::gc($lifetime);
        }

        $now = $this->currentTime();

        return $this->prune(fn (Builder $query) => $query->whereNull('user_id')->where('last_activity', '<=', $now - $lifetime))
            + $this->prune(fn (Builder $query) => $query->whereNotNull('user_id')->where('last_activity', '<=', $now - $this->memberMinutes * 60));
    }

    /**
     * Finds the rows with a plain read and deletes them by id, a few at a time, so that on SQLite, where
     * one write shuts out every other, the rest of the site waits for a few rows at most.
     *
     * @param  Closure(Builder): mixed  $expired
     */
    private function prune(Closure $expired): int
    {
        $ids = $this->getQuery()->tap($expired)->orderBy('last_activity')->limit(self::GC_ROWS)->pluck('id');

        // The condition again, so that a session used since the read is kept.
        return $ids->chunk(self::GC_STATEMENT_ROWS)
            ->sum(fn (Collection $chunk): int => $this->getQuery()->whereIn('id', $chunk->values())->tap($expired)->delete());
    }
}
