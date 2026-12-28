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

    private readonly SafeHttpFetcher $fetcher;

    public function __construct(SafeHttpFetcher $fetcher)
    {
        $this->fetcher = $fetcher->toOperatorAddress();
    }

    /** @throws SignInFailed */
    public function authorizationUrl(Provider $provider, Attempt $attempt): string
    {
        $endpoint = $this->metadata($provider)['authorization_endpoint'];

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query(($attempt->purpose === null ? [] : ['max_age' => '0'] + $provider->freshParameters) + $provider->parameters + [
            'response_type' => 'code',
            'client_id' => $provider->clientId,
            'redirect_uri' => $provider->callbackUrl(),
            'scope' => $provider->scope,
            'state' => $attempt->state,
            'nonce' => $attempt->nonce,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $attempt->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /** @throws SignInFailed */
    public function identity(Provider $provider, Attempt $attempt, #[SensitiveParameter] string $code): Identity
    {
        $token = $this->token($provider, $attempt, $code);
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

        return Identity::of($provider, $claims);
    }

    /**
     * What the provider publishes about itself.
     *
     * @return array<string, mixed>
     *
     * @throws SignInFailed
     */
    public function metadata(Provider $provider, bool $fresh = false): array
    {
        $slot = 'external-sign-in.metadata.'.hash('sha256', $provider->issuer);
        $held = $fresh ? null : Cache::get($slot);
        if (is_array($held)) {
            return $held;
        }

        try {
            $answer = $this->fetcher->get($provider->issuer.'/.well-known/openid-configuration', self::MAX_BYTES);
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

    /** @throws SignInFailed */
    private function token(Provider $provider, Attempt $attempt, #[SensitiveParameter] string $code): string
    {
        $metadata = $this->metadata($provider);
        $body = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $provider->callbackUrl(), 'code_verifier' => $attempt->verifier];
        $headers = ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'];

        $ways = $metadata['token_endpoint_auth_methods_supported'] ?? null;
        // Left out, it means the header (OpenID Connect Discovery 1.0, section 3).
        if (is_array($ways) ? ! in_array('client_secret_basic', $ways, true) : $provider->secretInBody) {
            $body += ['client_id' => $provider->clientId, 'client_secret' => $provider->clientSecret];
        } else {
            $headers['Authorization'] = 'Basic '.base64_encode(urlencode($provider->clientId).':'.urlencode($provider->clientSecret));
        }

        try {
            $answer = $this->fetcher->post($metadata['token_endpoint'], http_build_query($body), $headers, self::MAX_BYTES);
        } catch (OutboundException $e) {
            throw new SignInFailed('token: '.$e->getMessage());
        }
        $said = $answer->truncated ? null : json_decode($answer->body, true);
        if ($answer->status !== 200 || ! is_array($said) || ! is_string($said['id_token'] ?? null)) {
            throw new SignInFailed('token: status '.$answer->status.(is_array($said) && is_string($said['error'] ?? null) ? ' '.$said['error'] : ''));
        }

        return $said['id_token'];
    }
}
