<?php

namespace App\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use SensitiveParameter;

/**
 * An AI account (members.owner_member_id) reaches the site only through a personal access token, so
 * it is excluded in the one query every guard lookup builds on, in SQL so the row is never hydrated
 * into an Authenticatable. Sanctum resolves a bearer token's holder through the polymorphic
 * tokenable, not through this provider, so an AI account's own tokens are unaffected.
 */
class MemberUserProvider extends EloquentUserProvider
{
    /**
     * @param  Model|null  $model
     * @return \Illuminate\Database\Eloquent\Builder<*>
     */
    protected function newModelQuery($model = null)
    {
        return parent::newModelQuery($model)->whereNull('owner_member_id');
    }

    /** What the password reset finds its member by. */
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials): ?Authenticatable
    {
        $named = array_filter($credentials, fn (string $key) => ! str_contains($key, 'password'), ARRAY_FILTER_USE_KEY);

        return array_keys($named) === ['email'] && is_string($named['email'])
            ? LoginAddress::member($this->newModelQuery(), $named['email'])
            : parent::retrieveByCredentials($credentials);
    }
}
