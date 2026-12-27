<?php

declare(strict_types=1);

namespace App\Auth;

use App\Database\StoredTime;
use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Contracts\Auth\CanResetPassword;

/** The framework reads the token's time as a string on PHP's clock; the database holds it in UTC. */
class PasswordResetTokens extends DatabaseTokenRepository
{
    /** In one statement: of two requests at once, the framework's delete and insert let the second fail. */
    public function create(CanResetPassword $user)
    {
        $token = $this->createNewToken();
        $this->getTable()->upsert($this->getPayload($user->getEmailForPasswordReset(), $token), ['email']);

        return $token;
    }

    protected function tokenExpired($createdAt)
    {
        return StoredTime::parse($createdAt)->addSeconds($this->expires)->isPast();
    }

    protected function tokenRecentlyCreated($createdAt)
    {
        return $this->throttle > 0 && StoredTime::parse($createdAt)->addSeconds($this->throttle)->isFuture();
    }
}
