<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\ProxySignIn\ProxyKeys;
use App\Auth\Reauth\ReauthLogin;
use App\Features\Auth\RegistrationMode;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Outbound\SafeHttpFetcher;
use App\Services\SnsSettingService;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use App\Support\SnsSettingKey;
use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOutboundTransport;
use Tests\TestCase;

class ProxySignInTest extends TestCase
{
    use FakesOutboundTransport;
    use RefreshDatabase;

    private const ISSUER = 'https://team.example.com';

    private const AUDIENCE = 'aud-of-this-site';

    private const HEADER = 'Cf-Access-Jwt-Assertion';

    private static ?OpenSSLAsymmetricKey $key = null;

    protected function setUp(): void
    {
        parent::setUp();

        self::$key ??= self::newKey();
        config([
            'openpne.proxy_sign_in.issuer' => self::ISSUER,
            'openpne.proxy_sign_in.audience' => self::AUDIENCE,
        ]);
        $this->holdKeys(['k1' => self::$key]);
    }

    private static function newKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($key !== false);

        return $key;
    }

    /** @return array<string, string> */
    private static function jwk(string $id, OpenSSLAsymmetricKey $key): array
    {
        $rsa = openssl_pkey_get_details($key)['rsa'];

        return ['kid' => $id, 'kty' => 'RSA', 'alg' => 'RS256', 'use' => 'sig', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])];
    }

    /** @param array<string, OpenSSLAsymmetricKey> $keys */
    private function holdKeys(array $keys, int $age = 0): void
    {
        $held = [];
        foreach ($keys as $id => $key) {
            $held[$id] = self::jwk($id, $key);
        }
        Cache::put('proxy-sign-in.keys.'.hash('sha256', ProxyKeys::url()), ['at' => now()->getTimestamp() - $age, 'keys' => $held]);
    }

    /** @param array<string, mixed> $claims */
    private function token(string $email, array $claims = [], string $kid = 'k1', ?OpenSSLAsymmetricKey $key = null): string
    {
        return JWT::encode(array_filter($claims + [
            'iss' => self::ISSUER, 'aud' => [self::AUDIENCE], 'email' => $email, 'sub' => 'u-'.$email,
            'iat' => time(), 'exp' => time() + 600,
        ], static fn (mixed $claim): bool => $claim !== null), $key ?? self::$key, 'RS256', $kid);
    }

    /** @param list<Response> $answers */
    private function fakeOutbound(array $answers): void
    {
        $this->resolvesTo('team.example.com', ['93.184.215.14']);
        foreach ($answers as $answer) {
            $this->queueResponse($answer);
        }
        $this->app->instance(SafeHttpFetcher::class, $this->fakeFetcher());
    }

    private function visit(string $url, ?string $token): TestResponse
    {
        // Each request resolves the login from the session anew, as a real one does.
        $this->app['auth']->forgetGuards();

        return $this->get($url, $token === null ? [] : [self::HEADER => $token]);
    }

    public function test_the_member_with_the_vouched_address_is_signed_in_on_the_page_asked_for(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);

        $this->visit('/member/config', $this->token('Hanako@Example.com'))->assertOk();
        $this->assertAuthenticatedAs($member, 'member');

        $login = ReauthLogin::identifier(session()->driver());
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertOk();
        $this->assertSame($login, ReauthLogin::identifier(session()->driver()), 'The next page begins no login of its own.');
    }

    public function test_nothing_is_read_while_either_setting_is_missing(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);

        foreach (['issuer', 'audience'] as $name) {
            $before = config('openpne.proxy_sign_in.'.$name);
            config(['openpne.proxy_sign_in.'.$name => null]);
            $this->visit('/member/config', $this->token('hanako@example.com'))->assertRedirect('/login');
            $this->assertSame(Verdict::Fail, app(SettingsCheck::class)->proxySignIn()?->verdict);
            config(['openpne.proxy_sign_in.'.$name => $before]);
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function claimsThatDoNotHold(): array
    {
        return [
            'another site of the same proxy' => [['aud' => ['aud-of-another-site']]],
            'no audience' => [['aud' => null]],
            'another issuer' => [['iss' => 'https://other.example.com']],
            'expired' => [['exp' => time() - 3600]],
            'no expiry' => [['exp' => null]],
            'an address the proxy did not confirm' => [['email_verified' => false]],
            'a service token, which names nobody' => [['email' => null, 'sub' => '', 'common_name' => 'x.access']],
        ];
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('claimsThatDoNotHold')]
    public function test_a_token_that_does_not_hold_signs_nobody_in(array $claims): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);
        $token = $this->token('hanako@example.com', $claims);

        $this->visit('/member/config', $token)->assertRedirect('/login');
        $this->assertGuest('member');
    }

    public function test_a_forged_signature_signs_nobody_in(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);
        $public = openssl_pkey_get_details(self::$key)['key'];
        $claims = ['iss' => self::ISSUER, 'aud' => self::AUDIENCE, 'email' => 'hanako@example.com', 'exp' => time() + 600];
        $unsigned = JWT::urlsafeB64Encode('{"alg":"none","kid":"k1"}').'.'.JWT::urlsafeB64Encode((string) json_encode($claims)).'.';

        foreach ([
            $this->token('hanako@example.com', key: self::newKey()),
            JWT::encode($claims, $public, 'HS256', 'k1'),
            $unsigned,
            'hanako@example.com',
        ] as $token) {
            $this->visit('/member/config', $token)->assertRedirect('/login');
            $this->assertGuest('member');
        }
    }

    public function test_the_bare_address_header_is_not_read(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);

        $this->get('/member/config', ['Cf-Access-Authenticated-User-Email' => 'hanako@example.com'])->assertRedirect('/login');
    }

    public function test_another_person_at_the_proxy_never_sees_the_login_before_them(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);
        $taro = Member::factory()->create(['email' => 'taro@example.com']);
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertOk();

        $this->visit('/member/config', $this->token('taro@example.com'))->assertOk();
        $this->assertAuthenticatedAs($taro, 'member');

        $this->visit('/member/config', $this->token('nobody@example.com'))->assertRedirect('/login');
        $this->assertGuest('member');
    }

    public function test_the_session_alone_opens_nothing_past_the_proxy(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertOk();

        $this->visit('/member/config', null)->assertRedirect('/login');
        $this->assertGuest('member');
    }

    public function test_a_login_from_before_the_setting_ends_only_for_another_member(): void
    {
        $hanako = Member::factory()->create(['email' => 'hanako@example.com']);
        $taro = Member::factory()->create(['email' => 'taro@example.com']);
        $signIn = fn () => $this->post('/login', ['email' => 'hanako@example.com', 'password' => 'password']);

        $signIn();
        $this->visit('/member/config', $this->token('hanako-at-work@example.com'))->assertOk();
        $this->assertAuthenticatedAs($hanako, 'member');
        $this->visit('/member/config', $this->token('someone-else@example.com'))->assertRedirect('/login');

        $signIn();
        $this->visit('/member/config', $this->token('taro@example.com'))->assertOk();
        $this->assertAuthenticatedAs($taro, 'member');
    }

    public function test_the_login_page_says_why_nobody_was_signed_in(): void
    {
        Member::factory()->create(['email' => 'stopped@example.com', 'is_login_rejected' => true]);

        $this->visit('/login', $this->token('nobody@example.com'))->assertOk()->assertSee('nobody@example.com');
        $this->visit('/login', $this->token('stopped@example.com'))->assertOk()->assertSee('stopped@example.com');
        $this->assertGuest('member');
        $this->visit('/login', null)->assertOk()->assertDontSee('stopped@example.com');
    }

    public function test_a_request_beside_the_page_begins_no_login(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);

        $this->get('/member/config', [self::HEADER => $this->token('hanako@example.com'), 'Sec-Fetch-Dest' => 'image'])->assertRedirect('/login');
        $this->assertGuest('member');
    }

    public function test_the_admin_panel_still_asks_who_it_is(): void
    {
        $admin = Member::factory()->create(['email' => 'admin@example.com']);
        $admin->forceFill(['admin_granted_at' => now(), 'admin_generation' => 1])->save();

        $this->visit('/admin', $this->token('admin@example.com'))->assertRedirect(route('member.admin_entry'));
        $this->assertAuthenticatedAs($admin, 'member');
    }

    public function test_a_logout_goes_on_to_the_proxys(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);
        $token = $this->token('hanako@example.com');

        $this->visit('/member/config', $token);
        $this->post('/logout', [], [self::HEADER => $token])->assertRedirect('/cdn-cgi/access/logout');
        $this->assertGuest('member');

        $this->visit('/member/config', $token);
        $this->post('/logout', [], [self::HEADER => $token, 'X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', '/cdn-cgi/access/logout');
    }

    public function test_a_new_person_registers_without_a_mail_where_anyone_may(): void
    {
        app(SnsSettingService::class)->put(SnsSettingKey::RegistrationMode, RegistrationMode::Open->value);
        $token = $this->token('new@example.com');

        $form = $this->visit('/register', $token)->assertRedirect()->headers->get('Location');
        $this->assertSame($form, $this->visit('/register', $token)->headers->get('Location'), 'A form open in another tab goes on working.');
        $this->assertSame('new@example.com', RegistrationToken::sole()->email);
        $this->visit((string) $form, $token)->assertOk()->assertSee('new@example.com');

        // Another person in the same browser gets a link of their own.
        $this->assertNotSame($form, $this->visit('/register', $this->token('other@example.com'))->headers->get('Location'));
    }

    public function test_a_new_person_needs_an_invitation_elsewhere(): void
    {
        app(SnsSettingService::class)->put(SnsSettingKey::RegistrationMode, RegistrationMode::Invite->value);

        $this->visit('/register', $this->token('new@example.com'))->assertNotFound();
        $this->assertSame(0, RegistrationToken::count());
    }

    public function test_a_new_key_is_read_once_a_minute_at_most(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);
        $next = self::newKey();
        $this->fakeOutbound([new Response(200, [], (string) json_encode(['keys' => [self::jwk('k2', $next)]]))]);

        $this->visit('/member/config', $this->token('hanako@example.com', kid: 'made-up'))->assertRedirect('/login');
        // The reading the made-up one caused brought the new key.
        $this->visit('/member/config', $this->token('hanako@example.com', kid: 'k2', key: $next))->assertOk();
        $this->assertAuthenticatedAs($member, 'member');
        $this->visit('/member/config', $this->token('hanako@example.com', kid: 'made-up-2'))->assertRedirect('/login');
        $this->assertCount(1, $this->outboundRequests);
    }

    public function test_the_keys_held_go_on_while_the_proxy_cannot_be_read(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);
        $this->holdKeys(['k1' => self::$key], age: 7200);
        $this->fakeOutbound([new Response(503)]);

        $this->visit('/member/config', $this->token('hanako@example.com'))->assertOk();
    }

    public function test_the_check_reads_the_keys(): void
    {
        $this->fakeOutbound([
            new Response(200, [], (string) json_encode(['keys' => [self::jwk('k1', self::$key)]])),
            new Response(200, [], '{"keys":[{"kid":"s","kty":"oct","alg":"HS256","k":"c2VjcmV0"}]}'),
        ]);

        $this->assertSame(Verdict::Ok, app(SettingsCheck::class)->proxySignIn()?->verdict);
        $this->assertSame(Verdict::Fail, app(SettingsCheck::class)->proxySignIn()?->verdict, 'A shared secret is no key to verify with.');

        config(['openpne.proxy_sign_in.issuer' => null, 'openpne.proxy_sign_in.audience' => null]);
        $this->assertNull(app(SettingsCheck::class)->proxySignIn());
    }
}
