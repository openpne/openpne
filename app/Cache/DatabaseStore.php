<?php

declare(strict_types=1);

namespace App\Cache;

use App\Support\ReadOnlySite;
use Illuminate\Cache\DatabaseStore as FrameworkDatabaseStore;

/** A page that cannot store what it worked out is still a page ({@see ReadOnlySite::skip()}). */
class DatabaseStore extends FrameworkDatabaseStore
{
    public function put($key, $value, $seconds)
    {
        return ReadOnlySite::skip(fn () => parent::put($key, $value, $seconds), false);
    }

    public function add($key, $value, $seconds)
    {
        return ReadOnlySite::skip(fn () => parent::add($key, $value, $seconds), false);
    }

    protected function incrementOrDecrement($key, $value, \Closure $callback)
    {
        return ReadOnlySite::skip(fn () => parent::incrementOrDecrement($key, $value, $callback), false);
    }

    public function touch($key, $seconds)
    {
        return ReadOnlySite::skip(fn () => parent::touch($key, $seconds), false);
    }

    protected function forgetMany(array $keys)
    {
        return ReadOnlySite::skip(fn () => parent::forgetMany($keys), false);
    }

    protected function forgetManyIfExpired(array $keys, bool $prefixed = false)
    {
        return ReadOnlySite::skip(fn () => parent::forgetManyIfExpired($keys, $prefixed), false);
    }
}
