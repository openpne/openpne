<?php

declare(strict_types=1);

namespace App\Auth\External;

/** An OpenID Connect provider named in `.env` (docs/internals/security.md, "Signing in through an identity provider"). */
final readonly class Provider
{
    /** In an address and in the name of a setting. */
    private const string KEY = '/\A[a-z][a-z0-9_]{0,31}\z/';

    private const array PRESETS = [
        // The chooser, as a browser signed in to one Google account would else go on with it unasked.
        'google' => ['name' => 'Google', 'issuer' => 'https://accounts.google.com', 'parameters' => ['prompt' => 'select_account'],
            // It leaves out when the person signed in unless asked by name.
            'freshParameters' => ['claims' => '{"id_token":{"auth_time":{"essential":true}}}']],
        // It gives an address only to a channel allowed to ask for one, and refuses the whole request of any other.
        'line' => ['name' => 'LINE', 'issuer' => 'https://access.line.me', 'scope' => 'openid profile', 'secretInBody' => true],
    ];

    /** @param  array<string, string>  $parameters  sent along with the person */
    private function __construct(
        public string $key,
        public string $name,
        public string $issuer,
        public string $clientId,
        public string $clientSecret,
        public string $scope,
        public array $parameters,
        /** Whether a secret goes into the body where the provider does not say how it wants it. */
        public bool $secretInBody,
        /** Whether the addresses it gives are its own to give, so that one says who the member is. */
        public bool $ownsAddresses,
        /** @var array<string, string> sent along beside `max_age` where the person has to sign in anew */
        public array $freshParameters,
    ) {}

    /** @return array<string, self> those that can be used, by key */
    public static function all(): array
    {
        return array_filter(array_map(self::from(...), array_combine(self::keys(), self::keys())), static fn (self $provider): bool => $provider->lacks() === []);
    }

    /** @return list<string> as named, usable or not */
    public static function keys(): array
    {
        return array_map(strval(...), array_keys((array) config('openpne.sign_in_providers')));
    }

    public static function find(string $key): ?self
    {
        return self::all()[$key] ?? null;
    }

    public static function from(string $key): self
    {
        $setting = static fn (string $name): string => trim((string) config("openpne.sign_in_providers.{$key}.{$name}"));
        $preset = self::PRESETS[$key] ?? [];
        $issuer = $setting('issuer') ?: ($preset['issuer'] ?? '');

        return new self(
            key: $key,
            name: $setting('name') ?: ($preset['name'] ?? $key),
            issuer: rtrim($issuer, '/'),
            clientId: $setting('client_id'),
            clientSecret: $setting('client_secret'),
            scope: $preset['scope'] ?? 'openid email',
            parameters: $preset['parameters'] ?? [],
            secretInBody: $preset['secretInBody'] ?? false,
            ownsAddresses: filter_var($setting('owns_addresses'), FILTER_VALIDATE_BOOL),
            freshParameters: $preset['freshParameters'] ?? [],
        );
    }

    /** @return list<string> the settings that are missing or cannot be used, by the end of their name */
    public function lacks(): array
    {
        if (preg_match(self::KEY, $this->key) !== 1) {
            return ['PROVIDERS'];
        }

        return array_keys(array_filter([
            'ISSUER' => ! str_starts_with(strtolower($this->issuer), 'https://') || strlen($this->issuer) > 255,
            'CLIENT_ID' => $this->clientId === '',
            'CLIENT_SECRET' => $this->clientSecret === '',
        ]));
    }

    /** What is registered at the provider, by APP_URL: it takes no address but one it knows. */
    public function callbackUrl(): string
    {
        return rtrim((string) config('app.url'), '/').route('login.with.callback', ['provider' => $this->key], absolute: false);
    }

    /**
     * Google confirms addresses of other domains too, once, and does not hear when one goes to somebody else; it answers
     * for those of its own service and of the organizations it hosts (`hd`).
     */
    public function answersFor(string $address, ?string $hostedDomain): bool
    {
        return $this->ownsAddresses && ($this->issuer !== self::PRESETS['google']['issuer']
            || str_ends_with($address, '@gmail.com')
            // Not compared with the address, which may be in another domain of the same organization.
            || ($hostedDomain !== null && $hostedDomain !== ''));
    }
}
