<?php

declare(strict_types=1);

namespace App\Auth\External;

use App\Auth\Reauth\ReauthPurpose;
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
        /** The login that asked to connect the account or to confirm who it is, or null for signing in. */
        public ?string $login = null,
        /** What the login confirms who it is for; null where it connects the account. */
        public ?ReauthPurpose $purpose = null,
        public ?string $subject = null,
        /** The page a person registers on, which they left to do it with the account. */
        public ?string $registering = null,
        public int $at = 0,
        /** Whether the person is asked there to let the site ask after their account later. */
        public bool $consenting = false,
    ) {}

    public static function make(?string $registering = null): self
    {
        return self::fresh(registering: $registering);
    }

    public static function toConnect(string $login): self
    {
        return self::fresh($login);
    }

    public static function toConfirm(string $login, ReauthPurpose $purpose, ?string $subject): self
    {
        return self::fresh($login, $purpose, $subject);
    }

    /** The same trip once more, for what the provider hands out only then. */
    public function consenting(): self
    {
        return clone($this, ['state' => Str::random(40), 'nonce' => Str::random(40), 'verifier' => Str::random(64), 'at' => now()->getTimestamp(), 'consenting' => true]);
    }

    private static function fresh(?string $login = null, ?ReauthPurpose $purpose = null, ?string $subject = null, ?string $registering = null): self
    {
        return new self(Str::random(40), Str::random(40), Str::random(64), $login, $purpose, $subject, $registering, now()->getTimestamp());
    }

    public function keep(Session $session, Provider $provider): void
    {
        $session->put(self::SLOT, array_slice([...self::live($session), [
            'state' => $this->state, 'nonce' => $this->nonce, 'verifier' => $this->verifier, 'login' => $this->login,
            'purpose' => $this->purpose?->value, 'subject' => $this->subject, 'registering' => $this->registering, 'provider' => $provider->key, 'at' => $this->at, 'consenting' => $this->consenting,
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

        return new self($found['state'], $found['nonce'], $found['verifier'], $found['login'], ReauthPurpose::tryFrom((string) ($found['purpose'] ?? '')),
            $found['subject'] ?? null, $found['registering'] ?? null, $found['at'], $found['consenting'] ?? false);
    }

    /** @return list<array{state: string, nonce: string, verifier: string, login: string|null, purpose?: string|null, subject?: string|null, registering?: string|null, provider: string, at: int, consenting?: bool}> */
    private static function live(Session $session): array
    {
        $kept = $session->get(self::SLOT);
        $since = now()->subMinutes(self::MINUTES)->getTimestamp();

        return array_values(array_filter(is_array($kept) ? $kept : [], static fn (mixed $one): bool => is_array($one) && ($one['at'] ?? 0) >= $since));
    }
}
