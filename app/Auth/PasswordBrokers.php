<?php

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Auth\Passwords\PasswordBrokerManager;

/** The framework's brokers, with {@see PasswordResetTokens} where it names its own repository. */
class PasswordBrokers extends PasswordBrokerManager
{
    /** @param  array<string, mixed>  $config */
    protected function createTokenRepository(array $config)
    {
        if (($config['driver'] ?? null) === 'cache') {
            return parent::createTokenRepository($config);
        }

        $key = $this->app['config']['app.key'];

        return new PasswordResetTokens(
            $this->app['db']->connection($config['connection'] ?? null),
            $this->app['hash'],
            $config['table'],
            str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7)) : $key,
            ($config['expire'] ?? 60) * 60,
            $config['throttle'] ?? 0,
        );
    }
}
