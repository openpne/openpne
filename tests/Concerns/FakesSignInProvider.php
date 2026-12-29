<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\ExternalAccount;
use App\Models\Member;
use App\Outbound\SafeHttpFetcher;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;

/** An OpenID Connect provider named `company`, whose answers a test makes. */
trait FakesSignInProvider
{
    use FakesOutboundTransport;

    private const ISSUER = 'https://login.example.com/realms/staff';

    private static ?OpenSSLAsymmetricKey $key = null;

    /** @var array<string, mixed> what the provider answers beside the id_token */
    private array $answer = [];

    private function setUpProvider(): void
    {
        self::$key ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]) ?: null;
        config(['openpne.sign_in_providers' => ['company' => ['name' => 'Example', 'issuer' => self::ISSUER, 'client_id' => 'site', 'client_secret' => 'a-secret-of-at-least-32-characters']]]);
        // Inside the network the site stands in, as an organization's own often is.
        $this->resolvesTo('login.example.com', ['10.0.0.7']);
        $this->app->bind(SafeHttpFetcher::class, fn (): SafeHttpFetcher => $this->fakeFetcher());
    }

    /** @param array<string, mixed> $more */
    private function queueMetadata(array $more = []): void
    {
        $this->queueJson($more + [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => self::ISSUER.'/auth',
            'token_endpoint' => self::ISSUER.'/token',
            'jwks_uri' => self::ISSUER.'/certs',
        ]);
    }

    private function queueKeys(): void
    {
        $rsa = openssl_pkey_get_details(self::$key)['rsa'];
        $this->queueJson(['keys' => [['kid' => 'k1', 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])]]]);
    }

    /** @return array<string, string> what the person is sent to the provider with */
    private function leave(TestResponse $response): array
    {
        $response->assertRedirect();
        $this->assertStringStartsWith(self::ISSUER.'/auth?', (string) $response->headers->get('Location'));
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $sent);

        return $sent;
    }

    /**
     * @param  array<string, string>  $sent
     * @param  array<string, mixed>  $claims
     */
    private function comeBack(array $sent, array $claims = [], ?string $secret = null): TestResponse
    {
        $claims = array_filter($claims + [
            'iss' => self::ISSUER, 'aud' => 'site', 'sub' => 'sub-of-hanako', 'nonce' => $sent['nonce'], 'exp' => time() + 300, 'email' => 'hanako@example.com', 'email_verified' => true,
        ], static fn (mixed $claim): bool => $claim !== null);
        $this->queueJson(['id_token' => $secret === null ? JWT::encode($claims, self::$key, 'RS256', 'k1') : JWT::encode($claims, $secret, 'HS256')] + $this->answer);
        if ($secret === null && ! Cache::has('signing-keys.keys.'.hash('sha256', self::ISSUER.'/certs'))) {
            $this->queueKeys();
        }
        $this->app['auth']->forgetGuards();

        return $this->get('/login/with/company/callback?'.http_build_query(['code' => 'the-code', 'state' => $sent['state']]));
    }

    private function connected(string $subject = 'sub-of-hanako', ?Member $member = null, ?string $issuer = null): ExternalAccount
    {
        $issuer ??= self::ISSUER;

        return ExternalAccount::create([
            'member_id' => ($member ?? $this->hanako)->getKey(), 'issuer' => $issuer, 'issuer_hash' => hash('sha256', $issuer),
            'identity_hash' => hash('sha256', $issuer."\n".$subject), 'label' => 'hanako@example.com', 'created_at' => now(),
        ]);
    }
}
