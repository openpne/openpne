<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The database cache store drops an expired row only when its key is asked for again, and nothing asks again for
 * a rate limit's key made from an address that has not come back, or for a key named after a day (docs/internals/runtime.md, "Scheduled tasks").
 */
final class PruneExpiredCache
{
    /** A row expired this long is one no request is about to renew. */
    private const EXPIRED_SECONDS = 86400;

    /** SQLite before 3.32 takes 999 parameters in one statement. */
    private const CHUNK = 500;

    /** On SQLite a delete locks out every other write; back to back, the chunks would leave the others no turn. */
    private const PAUSE_MICROSECONDS = 50_000;

    /**
     * @param  float  $seconds  after which no further chunk is begun
     * @return int rows removed
     */
    public static function run(float $seconds): int
    {
        $store = Cache::store()->getStore();
        if (! $store instanceof DatabaseStore) {
            return 0;
        }

        $table = (string) config('cache.stores.'.Cache::getDefaultDriver().'.table');
        $expired = fn (): Builder => $store->getConnection()->table($table)
            ->where('expiration', '<', now()->getTimestamp() - self::EXPIRED_SECONDS);

        $deadline = microtime(true) + $seconds;
        $removed = 0;
        while (true) {
            // Read first and deleted by key: a delete over the range would lock the date index ahead of the rows, the other way round from the store's own writes.
            $keys = $expired()->orderBy('expiration')->limit(self::CHUNK)->pluck('key')->all();
            $removed += $keys === [] ? 0 : $expired()->whereIn('key', $keys)->delete();

            if (count($keys) < self::CHUNK || microtime(true) >= $deadline) {
                return $removed;
            }
            usleep(self::PAUSE_MICROSECONDS);
        }
    }
}
