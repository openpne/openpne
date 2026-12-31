<?php

declare(strict_types=1);

namespace App\Auth\External;

use App\Auth\SignedToken\KeysUnread;
use App\Auth\SignedToken\PublishedKeys;
use App\Auth\SignedToken\SignedToken;
use App\Outbound\OutboundException;
use App\Outbound\SafeHttpFetcher;
use App\Support\ReadOnlySite;
use Illuminate\Support\Facades\Cache;
use SensitiveParameter;

/** The authorization code flow of OpenID Connect, with PKCE. */
final class ProviderClient
{
    private const int FRESH_SECONDS = 3600;

    private const int MAX_BYTES = 262144;

    private const array ENDPOINTS = ['authorization_endpoint', 'token_endpoint', 'jwks_uri'];

    /** Shorter than this is a session's there. */
    private const int LASTING_SECONDS = 86400;

    private const int MAX_TOKEN = 8192;

    /** What a provider answers for an account that is stopped, or that has to sign in there again (OpenID Connect Core 1.0, section 3.1.2.6). */
    private const array STOPPED = ['invalid_grant', 'interaction_required', 'login_required', 'consent_required'];

    private readonly SafeHttpFetcher $fetcher;

    public function __construct(SafeHttpFetcher $fetcher)
    {
        $this->fetcher = $fetcher->toOperatorAddress();
    }

    /** @throws SignInFailed */
    public function authorizationUrl(Provider $provider, Attempt $attempt, ?Identity $again = null): string
    {
        $endpoint = $this->metadata($provider)['authorization_endpoint'];

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query(($attempt->purpose === null ? [] : ['max_age' => '0'] + $provider->freshParameters) + ($attempt->consenting ? ['prompt' => 'consent'] + array_filter(['login_hint' => $again?->address ?? $again?->confirmedAddress]) : []) + $provider->parameters + $provider->lastingParameters() + [
            'response_type' => 'code',
            'client_id' => $provider->clientId,
            'redirect_uri' => $provider->callbackUrl(),
            'scope' => $provider->lastingScope(),
            'state' => $attempt->state,
            'nonce' => $attempt->nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $attempt->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /** @throws SignInFailed */
    public function identity(Provider $provider, Attempt $attempt, #[SensitiveParameter] string $code): Identity
    {
        $said = $this->tokens($provider, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $provider->callbackUrl(), 'code_verifier' => $attempt->verifier]);
        $token = $said['id_token'] ?? null;
        if (! is_string($token)) {
            throw new SignInFailed('token: no id_token');
        }
        try {
            $claims = SignedToken::claims($token, new PublishedKeys($this->fetcher, $this->metadata($provider)['jwks_uri']), $provider->issuer, $provider->clientId, $provider->clientSecret);
        } catch (KeysUnread) {
            throw new SignInFailed('keys_unread');
        }

        $problem = match (true) {
            is_string($claims) => $claims,
            // One made for several takers says which of them asked.
            isset($claims->azp) && $claims->azp !== $provider->clientId => 'authorized_party',
            ! is_string($claims->nonce ?? null) || ! hash_equals($attempt->nonce, $claims->nonce) => 'nonce',
            ! is_string($claims->sub ?? null) || $claims->sub === '' => 'subject',
            default => null,
        };
        if ($problem !== null || is_string($claims)) {
            throw new SignInFailed((string) $problem);
        }

        return Identity::of($provider, $claims, $provider->signsOutStopped ? self::lasting($said) : null);
    }

    /**
     * What the provider publishes about itself.
     *
     * @return array<string, mixed>
     *
     * @throws SignInFailed
     */
    public function metadata(Provider $provider, bool $fresh = false, ?float $deadline = null): array
    {
        $slot = 'external-sign-in.metadata.'.hash('sha256', $provider->issuer);
        $held = $fresh ? null : Cache::get($slot);
        if (is_array($held)) {
            return $held;
        }

        try {
            $answer = $this->fetcher->get($provider->issuer.'/.well-known/openid-configuration', self::MAX_BYTES, $deadline);
        } catch (OutboundException $e) {
            throw new SignInFailed('metadata: '.$e->getMessage());
        }
        $said = $answer->status === 200 && ! $answer->truncated ? json_decode($answer->body, true) : null;
        if (! is_array($said)) {
            throw new SignInFailed('metadata: status '.$answer->status);
        }
        // Another's would have the person sign in with one and be taken for whom the other names.
        if (! is_string($said['issuer'] ?? null) || rtrim($said['issuer'], '/') !== $provider->issuer) {
            throw new SignInFailed('metadata: issuer '.(is_string($said['issuer'] ?? null) ? $said['issuer'] : 'missing'));
        }
        foreach (self::ENDPOINTS as $name) {
            if (! is_string($said[$name] ?? null) || ! str_starts_with(strtolower($said[$name]), 'https://')) {
                throw new SignInFailed('metadata: '.$name);
            }
        }

        $kept = array_intersect_key($said, array_flip([...self::ENDPOINTS, 'token_endpoint_auth_methods_supported']));
        ReadOnlySite::skip(static fn () => Cache::put($slot, $kept, self::FRESH_SECONDS));

        return $kept;
    }

    /**
     * Whether the account still stands there, asked with what its last sign-in or the last asking left.
     *
     * @return string what to ask with next time
     *
     * @throws AccountStopped where the person cannot go on there, or has to sign in anew
     * @throws SignInFailed where the provider did not say
     */
    public function renew(Provider $provider, #[SensitiveParameter] string $token, float $deadline): string
    {
        $said = $this->tokens($provider, ['grant_type' => 'refresh_token', 'refresh_token' => $token], $deadline);

        return self::usable($said['refresh_token'] ?? null) ?? $token;
    }

    /**
     * Null also for one that ends with the session there: it would run out while the member is away, and log them out.
     *
     * @param  array<string, mixed>  $said
     */
    private static function lasting(#[SensitiveParameter] array $said): ?string
    {
        $seconds = $said['refresh_expires_in'] ?? 0;

        return is_numeric($seconds) && $seconds > 0 && $seconds < self::LASTING_SECONDS ? null : self::usable($said['refresh_token'] ?? null);
    }

    private static function usable(#[SensitiveParameter] mixed $token): ?string
    {
        return is_string($token) && $token !== '' && strlen($token) <= self::MAX_TOKEN ? $token : null;
    }

    /**
     * @param  array<string, string>  $body
     * @return array<string, mixed>
     *
     * @throws SignInFailed
     * @throws AccountStopped only where a token was sent to be renewed
     */
    private function tokens(Provider $provider, #[SensitiveParameter] array $body, ?float $deadline = null): array
    {
        $metadata = $this->metadata($provider, deadline: $deadline);
        $headers = ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'];

        $ways = $metadata['token_endpoint_auth_methods_supported'] ?? null;
        // Left out, it means the header (OpenID Connect Discovery 1.0, section 3).
        if (is_array($ways) ? ! in_array('client_secret_basic', $ways, true) : $provider->secretInBody) {
            $body += ['client_id' => $provider->clientId, 'client_secret' => $provider->clientSecret];
        } else {
            $headers['Authorization'] = 'Basic '.base64_encode(urlencode($provider->clientId).':'.urlencode($provider->clientSecret));
        }

        try {
            $answer = $this->fetcher->post($metadata['token_endpoint'], http_build_query($body), $headers, self::MAX_BYTES, $deadline);
        } catch (OutboundException $e) {
            throw new SignInFailed('token: '.$e->getMessage());
        }
        $said = $answer->truncated ? null : json_decode($answer->body, true);
        if ($answer->status === 200 && is_array($said)) {
            return $said;
        }

        $error = is_array($said) && is_string($said['error'] ?? null) ? $said['error'] : '';
        if ($body['grant_type'] === 'refresh_token' && $answer->status >= 400 && $answer->status < 500 && in_array($error, self::STOPPED, true)) {
            throw new AccountStopped($error);
        }

        throw new SignInFailed('token: status '.$answer->status.($error === '' ? '' : ' '.$error));
    }
}
