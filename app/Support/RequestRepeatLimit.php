<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Call it right after the new request's row is written, in the same transaction, and throw on a
 * refusal so the row rolls back. A commit failing after the spend keeps it spent unless the cache
 * store writes through that same database connection.
 */
final class RequestRepeatLimit
{
    private const WINDOW_SECONDS = 86_400;

    public static function max(): int
    {
        return max(0, (int) config('openpne.throttle.request_repeat'));
    }

    /** 0 once an attempt is spent; otherwise the seconds until one frees up, and nothing is spent. */
    public static function spend(string $kind, int|string $actorId, int|string ...$target): int
    {
        $max = self::max();
        if ($max === 0) {
            return 0;
        }

        $key = 'request-repeat:'.$kind.':'.$actorId.':'.implode(':', $target);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return max(1, RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, self::WINDOW_SECONDS);

        return 0;
    }

    /** The refusal a member reads: the limit, then when the pair may send again. */
    public static function refusal(string $key, int $retryAfter): string
    {
        return __($key, [
            'max' => self::max(),
            'time' => LocalizedDate::dateTime(now()->addSeconds($retryAfter)),
        ]);
    }
}
