<?php

declare(strict_types=1);

namespace App\Auth;

use App\Database\StoredTime;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;

/** The framework reads the token's time as a string on PHP's clock; the database holds it in UTC. */
class PasswordResetTokens extends DatabaseTokenRepository
{
    protected function tokenExpired($createdAt)
    {
        return StoredTime::parse($createdAt)->addSeconds($this->expires)->isPast();
    }

    protected function tokenRecentlyCreated($createdAt)
    {
        return $this->throttle > 0 && StoredTime::parse($createdAt)->addSeconds($this->throttle)->isFuture();
    }
}
