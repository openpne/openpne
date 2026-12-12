<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Call it only once a new pending request is certain, inside the lock that decided so: a refused or
 * already-pending request must not spend an attempt. The window is fixed from the first attempt, and
 * a cache that is cleared or not shared between servers only ever counts fewer.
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
