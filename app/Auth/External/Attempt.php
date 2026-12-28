<?php

declare(strict_types=1);

namespace App\Auth\External;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/** One trip to a provider, kept in the session until the person is back. */
final readonly class Attempt
{
    private const string SLOT = 'external_sign_in';

    private const int MINUTES = 15;

    /** Several tabs may be on the way at once. */
    private const int AT_ONCE = 5;

    private function __construct(
        public string $state,
        public string $nonce,
        public string $verifier,
        /** The login that asked to connect the account, or null for signing in. */
        public ?string $login,
    ) {}

    public static function make(?string $login = null): self
    {
        return new self(Str::random(40), Str::random(40), Str::random(64), $login);
    }

    public function keep(Session $session, Provider $provider): void
    {
        $now = now()->getTimestamp();
        $session->put(self::SLOT, array_slice([...self::live($session), [
            'state' => $this->state, 'nonce' => $this->nonce, 'verifier' => $this->verifier, 'login' => $this->login, 'provider' => $provider->key, 'at' => $now,
        ]], -self::AT_ONCE));
    }

    /** Spent by being taken; null for one this browser did not begin, or not lately. */
    public static function take(Session $session, Provider $provider, string $state): ?self
    {
        $live = self::live($session);
        $found = array_find($live, static fn (array $one): bool => $one['provider'] === $provider->key && hash_equals($one['state'], $state));
        if ($found === null) {
            return null;
        }
        $session->put(self::SLOT, array_values(array_filter($live, static fn (array $one): bool => $one['state'] !== $found['state'])));

        return new self($found['state'], $found['nonce'], $found['verifier'], $found['login']);
    }

    /** @return list<array{state: string, nonce: string, verifier: string, login: string|null, provider: string, at: int}> */
    private static function live(Session $session): array
    {
        $kept = $session->get(self::SLOT);
        $since = now()->subMinutes(self::MINUTES)->getTimestamp();

        return array_values(array_filter(is_array($kept) ? $kept : [], static fn (mixed $one): bool => is_array($one) && ($one['at'] ?? 0) >= $since));
    }
}
