<?php

declare(strict_types=1);

namespace App\Auth\External;

use Illuminate\Support\Str;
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
    ) {}

    public static function of(Provider $provider, stdClass $claims): self
    {
        $email = $claims->email ?? null;
        // Not Str::lower(), which turns some letters that are not ASCII into ones that are.
        $address = is_string($email) && str_contains($email, '@') ? strtolower(trim($email)) : null;
        $label = array_find([$address, $claims->preferred_username ?? null, $claims->name ?? null], static fn (mixed $value): bool => is_string($value) && trim($value) !== '');
        $domain = $claims->hd ?? null;

        return new self(
            $provider,
            (string) $claims->sub,
            $label === null ? null : Str::limit(mb_scrub(trim($label)), 200),
            // Some providers send it as a word; where one leaves it out, that it owns its addresses is what the operator said.
            $address !== null && in_array($claims->email_verified ?? true, [true, 'true'], true) && $provider->answersFor($address, is_string($domain) ? $domain : null) ? $address : null,
        );
    }

    /** Compared by its bytes, which a column would not do in every database. */
    public function key(): string
    {
        return hash('sha256', $this->provider->issuer."\n".$this->subject);
    }
}
