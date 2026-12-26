<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Not `RateLimiter::tooManyAttempts` then `hit`: requests handled in parallel all pass that check
 * before any is counted, and `hit`'s first-hit correction can write a counter back to 1 over hits
 * made in parallel. Here each call decides on the number its own increment returned. Atomic where the
 * cache store's `add` and `increment` are, as on `database`, the default; `file` can lose increments.
 */
final class AtomicCounter
{
    /** The window runs from the first hit, and a count that cannot be taken reads as the largest. */
    public static function hit(string $key, int $seconds): int
    {
        $added = Cache::add($key, 0, $seconds);
        $count = Cache::increment($key);

        // The entry expired between the two calls.
        if (! is_int($count)) {
            Cache::add($key, 0, $seconds);
            $count = Cache::increment($key);
        }

        // Redis and `file` start an entry that expired between the two calls again without an expiry.
        // `touch` gives it one and leaves the count, which parallel hits may have raised, alone.
        if (! $added && $count === 1) {
            Cache::touch($key, $seconds);
        }

        return is_int($count) ? $count : PHP_INT_MAX;
    }

    /** 0 once an attempt is spent; otherwise the seconds until the window ends. */
    public static function spend(string $key, int $max, int $seconds): int
    {
        // Read first only so that refusing a flood does not write a row per request.
        $spent = (int) Cache::get($key, 0);

        // Before the count, as RateLimiter does, which shares some of these keys: the timer must not outlive the count,
        // or the next window would start with one about to end.
        if ($spent === 0) {
            Cache::add($key.':timer', now()->addSeconds($seconds)->getTimestamp(), $seconds);
        }
        $count = $spent < $max ? self::hit($key, $seconds) : PHP_INT_MAX;

        return $count <= $max ? 0 : self::secondsLeft($key);
    }

    /** What spend() would answer, with nothing spent. */
    public static function wait(string $key, int $max): int
    {
        return (int) Cache::get($key, 0) < $max ? 0 : self::secondsLeft($key);
    }

    private static function secondsLeft(string $key): int
    {
        return max(1, (int) Cache::get($key.':timer') - now()->getTimestamp());
    }
}
