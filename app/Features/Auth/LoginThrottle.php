<?php

namespace App\Features\Auth;

use Illuminate\Support\Facades\Cache;

/**
 * A tripped IP is asked for a CAPTCHA, never blocked, so this cannot be used to lock a victim out.
 * It is keyed by address alone because the per-(email, IP) login limiter gives one IP a fresh bucket
 * for every address it tries.
 */
class LoginThrottle
{
    public function challengeRequired(string $address): bool
    {
        return (int) Cache::get($this->key($address), 0) >= $this->threshold();
    }

    public function recordFailure(string $address, string $account): void
    {
        $key = $this->key($address);
        $end = now()->addMinutes($this->windowMinutes());

        // The window runs from the first failure at the address.
        if (Cache::add($key, 1, $end)) {
            Cache::put($key.':end', $end->getTimestamp(), $end);
        } else {
            Cache::increment($key);
        }

        // After the total, and a second short of its window: forgiveOwn() may then take off fewer than
        // were counted, never more.
        $left = (int) Cache::get($key.':end') - 1 - now()->getTimestamp();
        $accountKey = $this->accountKey($key, $account);
        if ($left > 0 && ! Cache::add($accountKey, 1, $left)) {
            Cache::increment($accountKey);
        }
    }

    /**
     * A sign-in settles the failures for the account it signed in to. The others at this address
     * belong to other accounts and stay until the window ends.
     */
    public function forgiveOwn(string $address, string $account): void
    {
        $key = $this->key($address);
        $accountKey = $this->accountKey($key, $account);

        // Two sign-ins at once must not take the same failures off twice; the later one leaves the
        // count as it is. Not Cache::lock(), which some stores do not have.
        if (! Cache::has($accountKey) || ! Cache::add($key.':settling', true, 10)) {
            return;
        }

        $own = (int) Cache::pull($accountKey, 0);
        if ($own > 0) {
            Cache::decrement($key, $own);
        }
        Cache::forget($key.':settling');
    }

    private function key(string $address): string
    {
        return 'login:fails:'.$address;
    }

    /** By the exact text: two spellings may be two accounts. */
    private function accountKey(string $key, string $account): string
    {
        return $key.':'.hash('sha256', $account);
    }

    private function threshold(): int
    {
        return (int) config('openpne.login.captcha_after_failures');
    }

    private function windowMinutes(): int
    {
        return (int) config('openpne.login.failure_window_minutes');
    }
}
