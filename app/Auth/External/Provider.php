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
        /** @var list<string> the domains of its addresses whose people become members by signing in, or `*` alone for any */
        public array $registers,
        /** Whether it is asked again and again after the accounts it signed in (AccountWatch). */
        public bool $signsOutStopped,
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

        $registers = array_values(array_filter(array_map(static fn (string $domain): string => ltrim(strtolower(trim($domain)), '@'), explode(',', $setting('registers')))));

        return new self(
            key: $key,
            name: $setting('name') ?: ($preset['name'] ?? $key),
            issuer: rtrim($issuer, '/'),
            clientId: $setting('client_id'),
            clientSecret: $setting('client_secret'),
            // The name of whoever it makes a member comes with their profile.
            scope: ($preset['scope'] ?? 'openid email').($registers !== [] && ! isset($preset['scope']) ? ' profile' : ''),
            parameters: $preset['parameters'] ?? [],
            secretInBody: $preset['secretInBody'] ?? false,
            ownsAddresses: filter_var($setting('owns_addresses'), FILTER_VALIDATE_BOOL),
            freshParameters: $preset['freshParameters'] ?? [],
            registers: $registers,
            signsOutStopped: filter_var($setting('signs_out_stopped'), FILTER_VALIDATE_BOOL) && self::cannotBeAsked($key) === null,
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
        return $this->ownsAddresses && (! $this->isGoogle()
            || str_ends_with($address, '@gmail.com')
            // Not compared with the address, which may be in another domain of the same organization.
            || ($hostedDomain !== null && $hostedDomain !== ''));
    }

    /** Whether signing in with an address it answers for makes someone a member. Anyone can have an account at Google, so there the organization counts and not the address. */
    public function registers(string $address, ?string $hostedDomain): bool
    {
        $domain = $this->isGoogle() ? strtolower((string) $hostedDomain) : substr($address, (int) strrpos($address, '@') + 1);

        return $this->registersWrongly() === null && $domain !== '' && ($this->registers === ['*'] || in_array($domain, $this->registers, true));
    }

    /** Why nobody is registered by it although the setting asks for that: `owns`, `anyone` or `domain`. */
    public function registersWrongly(): ?string
    {
        return match (true) {
            $this->registers === [] => null,
            ! $this->ownsAddresses => 'owns',
            $this->isGoogle() && array_intersect($this->registers, ['*', 'gmail.com', 'googlemail.com']) !== [] => 'anyone',
            $this->registers !== ['*'] && array_any($this->registers, static fn (string $domain): bool => preg_match('/\A[a-z0-9-]+(\.[a-z0-9-]+)+\z/', $domain) !== 1) => 'domain',
            default => null,
        };
    }

    /**
     * Why nobody is logged out by it although the setting asks for that: `line`, whose accounts are people's own and nobody's to
     * stop, or `shared` where another name has the same issuer, since a token is good only for the client it was given to.
     */
    public static function cannotBeAsked(string $key): ?string
    {
        $issuers = array_map(static fn (string $one): string => rtrim(trim((string) config("openpne.sign_in_providers.{$one}.issuer")) ?: (self::PRESETS[$one]['issuer'] ?? ''), '/'), array_combine(self::keys(), self::keys()));

        return match (true) {
            ($issuers[$key] ?? null) === self::PRESETS['line']['issuer'] => 'line',
            count(array_keys($issuers, $issuers[$key] ?? null, true)) > 1 => 'shared',
            default => null,
        };
    }

    /** What has it give a token to ask after the account with later: a scope, except at Google, which refuses that one. */
    public function lastingScope(): string
    {
        return $this->scope.($this->signsOutStopped && ! $this->isGoogle() ? ' offline_access' : '');
    }

    /** @return array<string, string> */
    public function lastingParameters(): array
    {
        return $this->signsOutStopped && $this->isGoogle() ? ['access_type' => 'offline'] : [];
    }

    private function isGoogle(): bool
    {
        return $this->issuer === self::PRESETS['google']['issuer'];
    }
}
