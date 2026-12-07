<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\OAuth;

use App\Models\Member;
use DateTimeImmutable;
use Laravel\Passport\Passport;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Builder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\Token\RegisteredClaims;
use Lcobucci\JWT\UnencryptedToken;

/**
 * Each case re-signs the claims of a token the site just issued, so its jti names a live row and only
 * the changed part can refuse it. The validator reads the wall clock, not Carbon, so the expired
 * token is minted with a past expiry rather than aged by time travel.
 */
class BearerSignatureTest extends OAuthTestCase
{
    public function test_the_issued_claims_re_signed_with_the_site_key_are_accepted(): void
    {
        $this->rpc($this->reissue($this->siteKey()), 'tools/list')->assertOk();
    }

    public function test_a_token_past_its_expiry_is_refused(): void
    {
        $this->rpc($this->reissue($this->siteKey(), new DateTimeImmutable('-1 minute')), 'tools/list')->assertUnauthorized();
    }

    public function test_a_token_signed_with_another_key_is_refused(): void
    {
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        openssl_pkey_export($other, $pem);

        $this->rpc($this->reissue($pem), 'tools/list')->assertUnauthorized();
    }

    private function siteKey(): string
    {
        return config('passport.private_key') ?: (string) file_get_contents(Passport::keyPath('oauth-private.key'));
    }

    private function reissue(string $privateKey, ?DateTimeImmutable $expiresAt = null): string
    {
        $issued = (new Parser(new JoseEncoder))->parse($this->connect(Member::factory()->create(), ['actor' => 'self'])['access_token']);
        $this->assertInstanceOf(UnencryptedToken::class, $issued);
        $claims = $issued->claims();
        $expiresAt ??= $claims->get(RegisteredClaims::EXPIRATION_TIME);
        $issuedAt = min($claims->get(RegisteredClaims::ISSUED_AT), $expiresAt->modify('-1 hour'));

        return (new Builder(new JoseEncoder, ChainedFormatter::default()))
            ->permittedFor(...$claims->get(RegisteredClaims::AUDIENCE))
            ->identifiedBy($claims->get(RegisteredClaims::ID))
            ->issuedAt($issuedAt)
            ->canOnlyBeUsedAfter($issuedAt)
            ->expiresAt($expiresAt)
            ->relatedTo($claims->get(RegisteredClaims::SUBJECT))
            ->withClaim('scopes', $claims->get('scopes'))
            ->getToken(new Sha256, InMemory::plainText($privateKey))
            ->toString();
    }
}
