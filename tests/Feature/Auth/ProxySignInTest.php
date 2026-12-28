<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\ProxySignIn\ProxySignIn;
use App\Auth\Reauth\ReauthLogin;
use App\Features\Auth\RegistrationMode;
use App\Http\Middleware\SignInThroughProxy;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Outbound\SafeHttpFetcher;
use App\Services\SnsSettingService;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use App\Support\ReadOnlySite;
use App\Support\SnsSettingKey;
use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Sleep;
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
        Cache::put('signing-keys.keys.'.hash('sha256', ProxySignIn::keysUrl()), ['at' => now()->getTimestamp() - $age, 'keys' => $held]);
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

    public function test_a_page_the_proxy_says_nothing_on_ends_no_login(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);
        $token = $this->token('hanako@example.com');
        $this->visit('/member/config', $token)->assertOk();
        $login = ReauthLogin::identifier(session()->driver());

        // A path let past the proxy, and a token that ran out on its way.
        $this->visit('/.well-known/nothing-here', null)->assertNotFound();
        $this->visit('/member/config', $this->token('hanako@example.com', ['exp' => time() - 3600]))->assertRedirect('/login');

        $this->visit('/member/config', $token)->assertOk();
        $this->assertAuthenticatedAs($member, 'member');
        $this->assertSame($login, ReauthLogin::identifier(session()->driver()));
    }

    public function test_a_password_login_past_the_proxy_is_not_held_to_the_one_before(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertOk();

        $this->visit('/login', null)->assertOk();
        $this->post('/login', ['email' => 'hanako@example.com', 'password' => 'password']);
        $this->visit('/member/config', null)->assertOk();
        $this->assertAuthenticatedAs($member, 'member');
    }

    /** @return array<string, array{string, string, bool}> */
    public static function spellings(): array
    {
        return [
            'letters that only look alike' => ['hanako@sports.example', "hanako@spor\u{02A6}.example", false],
            'the same in punycode' => ['hanako@sports.example', 'hanako@xn--spor-yic.example', false],
            'full-width letters' => ['hanako@sports.example', 'ｈａｎａｋｏ@sports.example', false],
            'an accent' => ['hanako@sports.example', 'hanakó@sports.example', false],
            'the Kelvin sign' => ['hanako@sports.example', "hana\u{212A}o@sports.example", false],
            'one domain in letters and in punycode' => ['hanako@xn--wgv71a.example', 'hanako@日本.example', true],
            'capitals' => ['hanako@sports.example', 'HANAKO@Sports.Example', true],
        ];
    }

    /** MySQL and MariaDB find the member by most of these. */
    #[DataProvider('spellings')]
    public function test_only_the_very_address_is_the_members(string $stored, string $vouched, bool $same): void
    {
        Member::factory()->create(['email' => $stored]);

        $answer = $this->visit('/member/config', $this->token($vouched));
        $same ? $answer->assertOk() : $answer->assertRedirect('/login');
        $this->assertSame($same, auth('member')->check());
    }

    public function test_a_forgotten_password_is_set_anew_while_the_proxy_signs_the_member_in(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);
        $token = $this->token('hanako@example.com');
        $this->visit('/member/config', $token)->assertOk();
        $login = ReauthLogin::identifier(session()->driver());

        $this->visit('/forgot-password', $token)->assertOk();
        $this->visit('/password-help', $token)->assertOk();
        $this->visit('/member/config', $token)->assertOk();
        $this->assertSame($login, ReauthLogin::identifier(session()->driver()), 'Looking at them ends nothing.');

        $reset = Password::broker()->createToken($member);
        $this->visit('/reset-password/'.$reset.'?email=hanako@example.com', $token)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->post('/reset-password', [
            'token' => $reset, 'email' => 'hanako@example.com', 'password' => 'a-new-passphrase-1', 'password_confirmation' => 'a-new-passphrase-1',
        ], [self::HEADER => $token])->assertSessionHasNoErrors()->assertRedirect('/login');
        $this->assertTrue(Hash::check('a-new-passphrase-1', (string) $member->refresh()->password));

        $said = session('status');
        $this->assertNotNull($said);
        $this->visit('/login', $token)->assertRedirect('/');
        $this->visit('/', $token)->assertOk()->assertSee($said);
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_the_identity_check_leads_to_a_new_password_only_behind_the_proxy(): void
    {
        $admin = Member::factory()->create(['email' => 'admin@example.com']);
        $admin->forceFill(['admin_granted_at' => now(), 'admin_generation' => 1])->save();
        $this->visit('/member/admin-entry', $this->token('admin@example.com'))->assertOk()->assertSee(route('password.request'));

        config(['openpne.proxy_sign_in.issuer' => null]);
        $this->actingAs($admin, 'member')->get('/member/admin-entry')->assertOk()->assertDontSee(route('password.request'));
    }

    public function test_what_was_sent_after_the_login_had_ended_is_said_to_be_lost(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);
        $token = $this->token('hanako@example.com');

        $this->from('/diary/new')->post('/member/config/password', [], [self::HEADER => $token])->assertRedirect('/login');
        $lost = session('error');
        $this->assertNotNull($lost);
        $this->visit('/login', $token)->assertRedirect('/diary/new');
        $this->visit('/diary/new', $token)->assertOk()->assertSee($lost);
    }

    public function test_the_login_page_keeps_what_another_page_had_to_say(): void
    {
        $this->withSession(['status' => 'Your account has been deleted.', '_flash.new' => ['status']]);

        $this->visit('/login', $this->token('nobody@example.com'))->assertOk()
            ->assertSee('Your account has been deleted.')->assertSee('nobody@example.com');
    }

    public function test_the_browsers_history_is_closed_to_the_next_person(): void
    {
        Member::factory()->create(['email' => 'hanako@example.com']);

        // Classic draws the page, so the word for Modern waits in the session.
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertOk();
        $this->assertTrue(session('inertia.clear_history'));
    }

    public function test_a_site_that_takes_no_write_is_read_as_the_member(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);
        $token = $this->token('hanako@example.com');
        // The tests that run beside this one share the usual one.
        $directory = sys_get_temp_dir().'/openpne-proxy-'.bin2hex(random_bytes(6));
        File::makeDirectory($directory.'/framework/views', recursive: true);
        $this->app->useStoragePath($directory);
        touch(ReadOnlySite::file());

        try {
            $this->visit('/member/config', $token)->assertOk();
            $this->assertAuthenticatedAs($member, 'member');
            $this->assertNull(session(SignInThroughProxy::SESSION_KEY));
            $this->visit('/login', $token)->assertRedirect('/');
        } finally {
            File::deleteDirectory($directory);
        }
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

        // Also where the login had run out by then.
        $this->app['auth']->forgetGuards();
        $this->post('/logout', [], [self::HEADER => $token])->assertRedirect('/cdn-cgi/access/logout');
        $this->assertNull(session('error'));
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

    public function test_whatever_keys_are_named_the_proxys_are_read_once_in_a_while(): void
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

    public function test_a_request_waits_for_the_keys_another_one_is_reading(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);
        $next = self::newKey();
        Sleep::fake();
        Sleep::whenFakingSleep(fn () => $this->holdKeys(['k2' => $next]));
        Cache::put('signing-keys.asked.'.hash('sha256', ProxySignIn::keysUrl()), 'reading');

        $this->visit('/member/config', $this->token('hanako@example.com', kid: 'k2', key: $next))->assertOk();
        $this->assertAuthenticatedAs($member, 'member');
        Sleep::assertSleptTimes(1);
    }

    public function test_the_login_outlasts_keys_that_cannot_be_read(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertOk();
        Cache::flush();
        $this->fakeOutbound([new Response(503), new Response(200, [], (string) json_encode(['keys' => [self::jwk('k1', self::$key)]]))]);

        // The first asks, and the second comes in the pause after it.
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertServiceUnavailable()->assertHeader('Retry-After')->assertDontSee('hanako@example.com');
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertServiceUnavailable();

        $this->travel(11)->seconds();
        $this->visit('/member/config', $this->token('hanako@example.com'))->assertOk();
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_an_elliptic_key_without_an_algorithm_is_read_by_its_curve(): void
    {
        $member = Member::factory()->create(['email' => 'hanako@example.com']);
        $key = openssl_pkey_new(['curve_name' => 'secp384r1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        assert($key !== false);
        $ec = openssl_pkey_get_details($key)['ec'];
        // A JWK carries the zeros a coordinate begins with, which OpenSSL leaves out: a few keys in a thousand have some.
        $whole = fn (string $coordinate): string => JWT::urlsafeB64Encode(str_pad($coordinate, 48, "\0", STR_PAD_LEFT));
        $jwk = ['kid' => 'e1', 'kty' => 'EC', 'crv' => 'P-384', 'x' => $whole($ec['x']), 'y' => $whole($ec['y'])];
        $this->fakeOutbound([new Response(200, [], (string) json_encode(['keys' => [$jwk]]))]);

        $claims = ['iss' => self::ISSUER, 'aud' => self::AUDIENCE, 'email' => 'hanako@example.com', 'exp' => time() + 600];
        $this->visit('/member/config', JWT::encode($claims, $key, 'ES384', 'e1'))->assertOk();
        $this->assertAuthenticatedAs($member, 'member');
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
