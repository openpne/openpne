<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/** Rows an administrator edits, kept in the cache until the save that clears them (docs/internals/runtime.md, "Cache reads"). */
final class CachedRows
{
    /**
     * A save may commit and clear the cache between the read of the rows and the write of the entry, which would then
     * keep the old rows for the whole $ttl. So the rows are read again once the entry is written: a save committed
     * before that read shows in it, and a later one clears the entry itself.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    public static function remember(string $key, int $ttl, Closure $read): mixed
    {
        $cached = Cache::memo()->get($key);
        if ($cached !== null) {
            return $cached;
        }

        $rows = $read();
        if (! Cache::memo()->put($key, $rows, $ttl)) {
            return $rows;
        }

        $now = $read();
        if ($now !== $rows) {
            Cache::memo()->forget($key);
        }

        return $now;
    }
}
