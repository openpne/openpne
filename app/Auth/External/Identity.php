<?php

declare(strict_types=1);

namespace App\Auth\External;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use SensitiveParameter;
use stdClass;

/** Who a provider says has signed in. */
final readonly class Identity
{
    private function __construct(
        public Provider $provider,
        public string $subject,
        /** What the settings show, for the person to know the account by. */
        public ?string $label,
        /** One that says who the member is, where the provider may say so. */
        public ?string $address,
        /** One the provider says the person has shown to be theirs, once; good for a new member's own, never for finding one. */
        public ?string $confirmedAddress,
        /** When the person signed in there, where it says. */
        public ?int $signedInAt,
        /** Whether signing in is enough to become a member. */
        public bool $registers = false,
        /** What the provider calls them, asked for only where it registers people. */
        public ?string $name = null,
        /** What the provider is asked after the account with later (AccountWatch). */
        #[SensitiveParameter]
        public ?string $refreshToken = null,
    ) {}

    public static function of(Provider $provider, stdClass $claims, #[SensitiveParameter] ?string $refreshToken = null): self
    {
        $email = $claims->email ?? null;
        // Not Str::lower(), which turns some letters that are not ASCII into ones that are.
        $address = is_string($email) && str_contains($email, '@') ? strtolower(trim($email)) : null;
        $label = array_find([$address, $claims->preferred_username ?? null, $claims->name ?? null], static fn (mixed $value): bool => is_string($value) && trim($value) !== '');
        $domain = $claims->hd ?? null;
        $said = $claims->email_verified ?? null;
        $owned = $address !== null && in_array($said ?? true, [true, 'true'], true) && $provider->answersFor($address, is_string($domain) ? $domain : null) ? $address : null;
        $signedInAt = $claims->auth_time ?? null;
        $registers = $owned !== null && $provider->registers($owned, is_string($domain) ? $domain : null);
        $name = $registers && is_string($claims->name ?? null) ? Str::trim((string) preg_replace('/\p{Cc}+/u', ' ', mb_scrub($claims->name))) : '';

        return new self(
            $provider,
            (string) $claims->sub,
            $label === null ? null : Str::limit(mb_scrub(trim($label)), 200),
            // Some providers send it as a word; where one leaves it out, that it owns its addresses is what the operator said.
            $owned,
            $owned ?? (in_array($said, [true, 'true'], true) ? $address : null),
            is_int($signedInAt) ? $signedInAt : null,
            $registers,
            $name === '' ? null : $name,
            $refreshToken,
        );
    }

    /** Whether the person signed in there after `$since`, by the provider's word; its clock may be a little behind. */
    public function signedInSince(int $since): bool
    {
        return $this->signedInAt !== null && $this->signedInAt >= $since - 60;
    }

    /** @return array{provider: string, subject: string, label: string|null, name: string|null, refresh: string|null} for a session to keep until the person has registered */
    public function toKeep(): array
    {
        return ['provider' => $this->provider->key, 'subject' => $this->subject, 'label' => $this->label, 'name' => $this->name,
            // A cookie does not hold it beside the rest.
            'refresh' => $this->refreshToken === null || config('session.driver') === 'cookie' ? null : Crypt::encryptString($this->refreshToken)];
    }

    /** @param  array{provider: string, subject: string, label: string|null, name?: string|null, refresh?: string|null}  $kept */
    public static function kept(array $kept): ?self
    {
        $provider = Provider::find($kept['provider']);

        try {
            $refreshToken = is_string($kept['refresh'] ?? null) ? Crypt::decryptString($kept['refresh']) : null;
        } catch (DecryptException) {
            $refreshToken = null;
        }

        return $provider === null ? null : new self($provider, $kept['subject'], $kept['label'], null, null, null, name: $kept['name'] ?? null, refreshToken: $refreshToken);
    }

    /** Compared by its bytes, which a column would not do in every database. */
    public function key(): string
    {
        return hash('sha256', $this->provider->issuer."\n".$this->subject);
    }
}
