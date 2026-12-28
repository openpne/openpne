<?php

declare(strict_types=1);

namespace App\Auth;

use Closure;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Support\Facades\Hash;

/**
 * Gives every answer to a request for a link, and every refused reset, the same work and the same time,
 * whichever address it is about (docs/internals/security.md, "Password policy").
 */
class EvenPasswordBroker extends PasswordBroker
{
    private const REFUSED_MICROSECONDS = 1_000_000;

    public function sendResetLink(#[\SensitiveParameter] array $credentials, ?Closure $callback = null)
    {
        $duration = $this->timeboxDuration;

        return $this->timebox->call(function () use ($credentials, $callback, $duration) {
            // The padding goes around the hash below, not only around the framework's part.
            $this->timeboxDuration = 0;
            try {
                $status = parent::sendResetLink($credentials, $callback);
            } finally {
                $this->timeboxDuration = $duration;
            }

            if (in_array($status, [static::INVALID_USER, static::RESET_THROTTLED], true)) {
                Hash::make('openpne-timing-equalizer');
            }

            return $status;
        }, $duration);
    }

    /** Longer than the check of a token takes. */
    public function reset(#[\SensitiveParameter] array $credentials, Closure $callback)
    {
        // The parent lets a reset that went through return at once.
        return $this->timebox->call(fn () => parent::reset($credentials, $callback), max($this->timeboxDuration, self::REFUSED_MICROSECONDS));
    }
}
