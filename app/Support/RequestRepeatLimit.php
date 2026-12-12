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

    /** False when the pair has used up its attempts; nothing is spent then. */
    public static function attempt(string $kind, int|string $actorId, int|string ...$target): bool
    {
        $max = self::max();
        if ($max === 0) {
            return true;
        }

        $key = 'request-repeat:'.$kind.':'.$actorId.':'.implode(':', $target);
        if (RateLimiter::tooManyAttempts($key, $max)) {
            return false;
        }

        RateLimiter::hit($key, self::WINDOW_SECONDS);

        return true;
    }
}
