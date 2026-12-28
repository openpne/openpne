<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\External\Provider;
use App\Auth\Reauth\ReauthCodeBudget;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Auth\SecondLoginStep;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Notifications\Member\ExternalAccountConnectedNotification;
use App\Notifications\Member\MfaLoginCodesPausedNotification;
use App\Notifications\Member\SecondStepFailedNotification;
use App\Outbound\SafeHttpFetcher;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;
use Database\Seeders\GadgetSeeder;
use Firebase\JWT\JWT;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\FakesOutboundTransport;
use Tests\TestCase;

/** docs/internals/security.md, "Signing in through an identity provider". */
class ExternalSignInTest extends TestCase
{
    use FakesOutboundTransport;
    use RefreshDatabase;

    private const ISSUER = 'https://login.example.com/realms/staff';

    private const PASSWORD = 'sufficiently-long-pw';

    private const NOT_CONNECTED = 'This Example account is not connected to a member yet. If you are already a member, sign in here first, then connect it under "External accounts" in the settings.';

    private static ?OpenSSLAsymmetricKey $key = null;

    private Member $hanako;

    protected function setUp(): void
    {
        parent::setUp();

        self::$key ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]) ?: null;
        config(['openpne.sign_in_providers' => ['company' => ['name' => 'Example', 'issuer' => self::ISSUER, 'client_id' => 'site', 'client_secret' => 'a-secret-of-at-least-32-characters']]]);
        // Inside the network the site stands in, as an organization's own often is.
        $this->resolvesTo('login.example.com', ['10.0.0.7']);
        $this->app->bind(SafeHttpFetcher::class, fn (): SafeHttpFetcher => $this->fakeFetcher());
        Member::factory()->create(['id' => 1]);
        $this->hanako = Member::factory()->create(['email' => 'hanako@example.com', 'password' => Hash::make(self::PASSWORD), 'locale' => 'en']);
        $this->app->setLocale('en');
        $this->withHeader('Accept-Language', 'en');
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
        $this->queueJson(['id_token' => $secret === null ? JWT::encode($claims, self::$key, 'RS256', 'k1') : JWT::encode($claims, $secret, 'HS256')]);
        if ($secret === null && ! Cache::has('signing-keys.keys.'.hash('sha256', self::ISSUER.'/certs'))) {
            $this->queueKeys();
        }
        $this->app['auth']->forgetGuards();

        return $this->get('/login/with/company/callback?'.http_build_query(['code' => 'the-code', 'state' => $sent['state']]));
    }

    /** @param array<string, mixed> $claims */
    private function signIn(array $claims = [], ?string $secret = null): TestResponse
    {
        if (! Cache::has('external-sign-in.metadata.'.hash('sha256', self::ISSUER))) {
            $this->queueMetadata();
        }

        return $this->comeBack($this->leave($this->get('/login/with/company')), $claims, $secret);
    }

    private function connected(string $subject = 'sub-of-hanako', ?Member $member = null, string $issuer = self::ISSUER): ExternalAccount
    {
        return ExternalAccount::create([
            'member_id' => ($member ?? $this->hanako)->getKey(), 'issuer' => $issuer, 'issuer_hash' => hash('sha256', $issuer),
            'identity_hash' => hash('sha256', $issuer."\n".$subject), 'label' => 'hanako@example.com', 'created_at' => now(),
        ]);
    }

    public function test_a_connected_account_signs_its_member_in_on_the_page_asked_for(): void
    {
        $account = $this->connected();
        $this->get('/member/config')->assertRedirect('/login');

        $this->signIn()->assertRedirect('/member/config');

        $this->assertAuthenticatedAs($this->hanako, 'member');
        $this->assertNotNull($account->fresh()?->last_used_at);
        [, $token] = $this->outboundRequests;
        parse_str((string) $token->getBody(), $asked);
        $this->assertSame('authorization_code', $asked['grant_type']);
        $this->assertSame(rtrim((string) config('app.url'), '/').'/login/with/company/callback', $asked['redirect_uri']);
        $this->assertSame('Basic '.base64_encode('site:a-secret-of-at-least-32-characters'), $token->getHeaderLine('Authorization'));
        $this->assertArrayNotHasKey('client_secret', $asked);
    }

    public function test_the_code_is_asked_for_with_the_proof_of_who_began(): void
    {
        $this->queueMetadata(['token_endpoint_auth_methods_supported' => ['client_secret_post']]);
        $this->connected();
        $sent = $this->leave($this->get('/login/with/company'));
        $this->comeBack($sent)->assertRedirect(route('home'));

        parse_str((string) $this->outboundRequests[1]->getBody(), $asked);
        $this->assertSame('S256', $sent['code_challenge_method']);
        $this->assertSame($sent['code_challenge'], rtrim(strtr(base64_encode(hash('sha256', $asked['code_verifier'], true)), '+/', '-_'), '='));
        $this->assertSame('a-secret-of-at-least-32-characters', $asked['client_secret']);
        $this->assertSame('', $this->outboundRequests[1]->getHeaderLine('Authorization'));
    }

    public function test_an_account_nobody_connected_signs_nobody_in_whatever_its_address(): void
    {
        $this->signIn()->assertRedirect('/login')->assertSessionHas('error', self::NOT_CONNECTED);
        $this->assertGuest('member');
        $this->assertDatabaseCount('external_accounts', 0);
    }

    public function test_an_answer_no_trip_of_this_browser_asked_for_is_refused_before_the_provider_is_asked(): void
    {
        $this->connected();
        $this->get('/login/with/company/callback?code=x&state=made-up')->assertRedirect('/login')->assertSessionHas('error');
        $this->assertSame([], $this->outboundRequests);

        $this->queueMetadata();
        $sent = $this->leave($this->get('/login/with/company'));
        $this->travel(16)->minutes();
        $this->get('/login/with/company/callback?code=x&state='.$sent['state'])->assertRedirect('/login')->assertSessionHas('error');
        $this->assertCount(1, $this->outboundRequests);
        $this->assertGuest('member');
    }

    public function test_an_answer_is_taken_once(): void
    {
        $this->connected();
        $this->queueMetadata();
        $sent = $this->leave($this->get('/login/with/company'));
        $this->comeBack($sent)->assertRedirect(route('home'));
        // Back in the browser: they are signed in already.
        $asked = count($this->outboundRequests);
        $this->get('/login/with/company/callback?code=x&state='.$sent['state'])->assertRedirect(route('home'))->assertSessionMissing('error');
        $this->assertCount($asked, $this->outboundRequests);
    }

    public function test_two_tabs_do_not_spoil_each_other(): void
    {
        $this->connected();
        $this->queueMetadata();
        $first = $this->leave($this->get('/login/with/company'));
        $this->leave($this->get('/login/with/company'));

        $this->comeBack($first)->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->hanako, 'member');
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function claimsThatDoNotHold(): array
    {
        return [
            'another issuer' => [['iss' => 'https://other.example.com']],
            'made for another site' => [['aud' => 'another-site']],
            'asked for by another site' => [['aud' => ['site', 'another-site'], 'azp' => 'another-site']],
            'expired' => [['exp' => time() - 3600]],
            'no expiry' => [['exp' => null]],
            'of another sign-in' => [['nonce' => 'another']],
            'no nonce' => [['nonce' => null]],
            'nobody' => [['sub' => null]],
        ];
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('claimsThatDoNotHold')]
    public function test_a_token_that_does_not_hold_signs_nobody_in(array $claims): void
    {
        $this->connected();
        $this->signIn($claims)->assertRedirect('/login')->assertSessionHas('error', 'Signing in with Example did not work just now. Please try again in a moment.');
        $this->assertGuest('member');
    }

    public function test_a_token_signed_with_the_secret_holds_and_with_any_other_does_not(): void
    {
        $this->connected();
        $this->signIn(secret: 'not-the-secret-but-just-as-long-one')->assertRedirect('/login');
        $this->assertGuest('member');

        $this->signIn(secret: 'a-secret-of-at-least-32-characters')->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->hanako, 'member');
    }

    public function test_an_answer_naming_another_provider_is_refused(): void
    {
        $this->connected();
        $this->queueMetadata();
        $sent = $this->leave($this->get('/login/with/company'));
        $this->get('/login/with/company/callback?'.http_build_query(['code' => 'x', 'state' => $sent['state'], 'iss' => 'https://other.example.com']))->assertRedirect('/login')->assertSessionHas('error');
        $this->assertCount(1, $this->outboundRequests);
    }

    public function test_someone_who_turns_back_at_the_provider_is_told_so(): void
    {
        $this->queueMetadata();
        $sent = $this->leave($this->get('/login/with/company'));
        $this->get('/login/with/company/callback?error=access_denied&state='.$sent['state'])->assertRedirect('/login')
            ->assertSessionHas('error', 'You came back from Example without signing in there.');
    }

    public function test_a_provider_that_is_down_or_names_another_leaves_the_login_page_as_it_is(): void
    {
        $this->queueResponse(new Response(503, [], ''));
        $this->get('/login/with/company')->assertRedirect('/login')->assertSessionHas('error');

        $this->queueMetadata(['issuer' => 'https://other.example.com']);
        $this->get('/login/with/company')->assertRedirect('/login')->assertSessionHas('error');

        $this->queueMetadata(['token_endpoint' => 'http://login.example.com/token']);
        $this->get('/login/with/company')->assertRedirect('/login')->assertSessionHas('error');
        $this->get('/login/with/nobody')->assertNotFound();
    }

    public function test_a_member_who_may_not_sign_in_does_not(): void
    {
        $this->connected();
        $this->hanako->forceFill(['is_login_rejected' => true])->save();

        $this->signIn()->assertRedirect('/login')->assertSessionHas('error', 'You cannot sign in now. Please ask the administrator.');
        $this->assertGuest('member');
    }

    public function test_the_authenticator_app_is_still_asked_for(): void
    {
        $this->connected();
        $this->hanako->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => encrypt((string) json_encode(['one-code']))])->save();

        $this->signIn()->assertRedirect(route('two-factor.login'));
        $this->assertGuest('member');
        $this->assertSame('Example', session(SecondLoginStep::VIA));

        Notification::fake();
        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->assertGuest('member');
        Notification::assertSentTo($this->hanako, SecondStepFailedNotification::class, fn (SecondStepFailedNotification $told): bool => str_contains($this->read($told), 'Someone signed in with your Example account')
            && ! str_contains($this->read($told), 'your password was')
            && ['second_step_failed_external', 'Example'] === [$told->toArray($this->hanako)['reason'], $told->toArray($this->hanako)['name']]);

        $this->post('/two-factor-challenge', ['recovery_code' => 'one-code'])->assertRedirect();
        $this->assertAuthenticatedAs($this->hanako, 'member');
    }

    public function test_a_code_mistyped_after_it_keeps_no_quiet_about_the_password(): void
    {
        $this->connected();
        $this->hanako->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => encrypt('[]')])->save();
        Notification::fake();

        $this->signIn();
        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->post('/login', ['email' => 'hanako@example.com', 'password' => self::PASSWORD])->assertRedirect(route('two-factor.login'));
        $this->post('/two-factor-challenge', ['code' => '000000']);

        Notification::assertSentToTimes($this->hanako, SecondStepFailedNotification::class, 2);
        Notification::assertSentTo($this->hanako, SecondStepFailedNotification::class, fn (SecondStepFailedNotification $told): bool => str_contains($this->read($told), 'The right password for your account was entered'));
    }

    public function test_the_mail_about_paused_codes_names_the_account_and_not_the_password(): void
    {
        $this->connected();
        $this->hanako->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => encrypt('[]')])->save();
        Notification::fake();
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->signIn();
        for ($i = 0; $i <= ReauthCodeBudget::MAX_CONSECUTIVE; $i++) {
            $this->post('/two-factor-challenge', ['code' => '000000']);
        }

        Notification::assertSentTo($this->hanako, MfaLoginCodesPausedNotification::class, fn (MfaLoginCodesPausedNotification $told): bool => str_contains($this->read($told), 'can use your Example account')
            && ! str_contains($this->read($told), 'knows your password'));
    }

    private function read(SecondStepFailedNotification|MfaLoginCodesPausedNotification|ExternalAccountConnectedNotification $told): string
    {
        return (string) $told->toMail($this->hanako)->render();
    }

    #[DataProvider('surfaces')]
    public function test_the_passkey_is_still_asked_for(string $surface): void
    {
        config(['openpne.surface_mode' => $surface.'_only']);
        $this->connected();
        $this->hanako->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);

        $this->signIn()->assertRedirect(route('login.passkey'));
        $this->assertGuest('member');
        $page = $this->get('/login/passkey')->assertOk();
        $surface === 'classic'
            ? $page->assertSee('You signed in with Example.')->assertDontSee('Your password is confirmed.')
            : $page->assertInertia(fn (Assert $inertia) => $inertia->where('via', 'Example'));
    }

    public function test_an_administrator_is_still_asked_who_they_are_at_the_panel(): void
    {
        $admin = $this->createAdmin();
        $this->connected(member: $admin);
        $this->get('/admin')->assertRedirect();

        $this->signIn();
        $this->assertAuthenticatedAs($admin, 'member');
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));
    }

    public function test_an_address_the_provider_owns_connects_its_member(): void
    {
        Notification::fake();
        config(['openpne.sign_in_providers.company.owns_addresses' => true]);

        $this->signIn(['email' => 'Hanako@Example.com'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->hanako, 'member');
        $this->assertSame((int) $this->hanako->getKey(), ExternalAccount::sole()->member_id);
        Notification::assertSentTo($this->hanako, ExternalAccountConnectedNotification::class);
    }

    public function test_an_address_handed_on_to_somebody_else_does_not_open_the_account_it_was_of(): void
    {
        config(['openpne.sign_in_providers.company.owns_addresses' => true]);
        $this->connected('sub-of-who-left');

        $this->signIn(['sub' => 'sub-of-who-came'])->assertRedirect('/login')->assertSessionHas('error', 'You have another Example account connected. Sign in with that one, or sign in here and disconnect it in the settings.');
        $this->assertGuest('member');
        $this->assertDatabaseCount('external_accounts', 1);
    }

    public function test_an_address_not_confirmed_or_nobodys_connects_nothing(): void
    {
        config(['openpne.sign_in_providers.company.owns_addresses' => true]);

        $this->signIn(['email_verified' => false])->assertRedirect('/login')->assertSessionHas('error', self::NOT_CONNECTED);
        $this->signIn(['email' => 'nobody@example.com'])->assertRedirect('/login')
            ->assertSessionHas('error', 'No member has the address nobody@example.com. If you are already a member, sign in here and change your address to it.');
        $this->assertDatabaseCount('external_accounts', 0);
    }

    public function test_google_speaks_only_for_the_addresses_it_gives_out(): void
    {
        config(['openpne.sign_in_providers' => ['google' => ['client_id' => 'x', 'client_secret' => 'y', 'owns_addresses' => true]]]);
        $google = Provider::find('google');

        $this->assertNotNull($google);
        $this->assertTrue($google->answersFor('hanako@gmail.com', null));
        $this->assertTrue($google->answersFor('hanako@example.com', 'example.com'));
        $this->assertFalse($google->answersFor('hanako@example.com', null));
    }

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['classic' => ['classic'], 'modern' => ['modern']];
    }

    #[DataProvider('surfaces')]
    public function test_a_member_connects_an_account_and_disconnects_it(string $surface): void
    {
        config(['openpne.surface_mode' => $surface.'_only']);
        Notification::fake();
        $settings = $surface === 'classic' ? route('member.config', ['category' => 'externalAccounts']) : route('member.config.external-accounts.edit');
        $this->logInMember($this->hanako);
        $this->get($settings)->assertOk();

        $this->post('/member/config/external-accounts/company/connect', ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->assertSame([], $this->outboundRequests);
        $this->queueMetadata();
        $sent = $this->leave($this->post('/member/config/external-accounts/company/connect', ['current_password' => self::PASSWORD]));
        $this->comeBack($sent)->assertRedirect($settings)->assertSessionHas('status', 'Your Example account is connected. You can sign in with it from now on.');
        $account = ExternalAccount::sole();
        $this->assertSame(['hanako@example.com', (int) $this->hanako->getKey()], [$account->label, $account->member_id]);
        Notification::assertSentTo($this->hanako, ExternalAccountConnectedNotification::class);
        $this->get($settings)->assertOk()->assertSee('hanako@example.com');

        $this->post("/member/config/external-accounts/{$account->id}/disconnect", ['current_password' => 'wrong'])->assertSessionHasErrors('current_password');
        $this->assertDatabaseCount('external_accounts', 1);
        $this->post("/member/config/external-accounts/{$account->id}/disconnect", ['current_password' => self::PASSWORD])->assertRedirect($settings)->assertSessionHas('status');
        $this->assertDatabaseCount('external_accounts', 0);
    }

    public function test_an_account_of_another_member_is_neither_taken_nor_removed(): void
    {
        $other = $this->connected(member: Member::factory()->create());
        $this->logInMember($this->hanako);
        $this->queueMetadata();

        $sent = $this->leave($this->post('/member/config/external-accounts/company/connect', ['current_password' => self::PASSWORD]));
        $this->comeBack($sent)->assertSessionHas('error', 'This Example account is connected to another member of this site.');
        $this->post("/member/config/external-accounts/{$other->id}/disconnect", ['current_password' => self::PASSWORD])->assertSessionHas('error', 'This has changed meanwhile. Please look at the list again.');
        $this->assertSame([$other->id], ExternalAccount::pluck('id')->all());
    }

    public function test_what_one_login_began_is_not_finished_under_another(): void
    {
        $this->logInMember($this->hanako);
        $this->queueMetadata();
        $sent = $this->leave($this->post('/member/config/external-accounts/company/connect', ['current_password' => self::PASSWORD]));
        $kept = session('external_sign_in');

        $this->post('/logout');
        $this->logInMember(Member::factory()->create());
        session(['external_sign_in' => $kept]);
        $this->comeBack($sent)->assertSessionHas('error');
        $this->assertDatabaseCount('external_accounts', 0);
    }

    public function test_a_sign_in_a_new_password_overtakes_does_not_outlive_it(): void
    {
        $account = $this->connected();
        $overtaken = false;
        DB::listen(function (QueryExecuted $query) use (&$overtaken, $account): void {
            if (! $overtaken && preg_match('/^select \* from .external_accounts. where .identity_hash./', $query->sql) === 1) {
                $overtaken = true;
                DB::table('external_accounts')->where('id', $account->id)->delete();
                DB::table('members')->where('id', $this->hanako->id)->increment('session_generation');
            }
        });

        $this->signIn()->assertRedirect('/login');
        $this->assertTrue($overtaken);
        $this->assertGuest('member');
    }

    public function test_a_provider_with_one_key_need_not_name_it(): void
    {
        $rsa = openssl_pkey_get_details(self::$key)['rsa'];
        $key = ['kty' => 'RSA', 'n' => JWT::urlsafeB64Encode($rsa['n']), 'e' => JWT::urlsafeB64Encode($rsa['e'])];
        $other = openssl_pkey_get_details(openssl_pkey_new(['private_key_bits' => 2048]) ?: throw new RuntimeException)['rsa'];
        $this->connected();
        $this->queueMetadata();

        foreach ([[[$key], '/'], [[$key + ['kid' => 'k1']], '/'], [[$key, ['kid' => 'k2', 'n' => JWT::urlsafeB64Encode($other['n'])] + $key], '/login']] as [$keys, $leads]) {
            foreach (['keys', 'asked'] as $slot) {
                Cache::forget('signing-keys.'.$slot.'.'.hash('sha256', self::ISSUER.'/certs'));
            }
            $this->app['auth']->guard('member')->logout();
            $sent = $this->leave($this->get('/login/with/company'));
            $this->queueJson(['id_token' => JWT::encode(['iss' => self::ISSUER, 'aud' => 'site', 'sub' => 'sub-of-hanako', 'nonce' => $sent['nonce'], 'exp' => time() + 300], self::$key, 'RS256')]);
            $this->queueJson(['keys' => $keys]);
            $this->app['auth']->forgetGuards();
            $this->get('/login/with/company/callback?'.http_build_query(['code' => 'the-code', 'state' => $sent['state']]))->assertRedirect($leads);
        }
    }

    public function test_a_provider_that_owns_addresses_promises_no_more_than_it_keeps(): void
    {
        config(['openpne.sign_in_providers.company.owns_addresses' => true]);
        Notification::fake();
        $this->signIn()->assertRedirect('/');

        Notification::assertSentTo($this->hanako, ExternalAccountConnectedNotification::class, fn (ExternalAccountConnectedNotification $told): bool => str_contains($this->read($told), 'Secure it there first') && ! str_contains($this->read($told), 'That disconnects it'));
        $account = ExternalAccount::firstOrFail();
        config(['openpne.surface_mode' => 'classic_only']);
        $this->get(route('member.reauth.show', ['purpose' => 'external-account-disconnect', 'subject' => $account->id]))->assertOk()->assertSee('connects itself again')->assertDontSee('It will no longer sign you in');
    }

    public function test_a_new_password_ends_every_account_elsewhere(): void
    {
        $this->connected();
        $token = Password::broker(config('fortify.passwords'))->createToken($this->hanako);
        $this->post('/reset-password', ['email' => 'hanako@example.com', 'token' => $token, 'password' => 'another-long-secret', 'password_confirmation' => 'another-long-secret'])->assertRedirect();

        $this->assertTrue(Hash::check('another-long-secret', (string) $this->hanako->fresh()?->password));
        $this->assertDatabaseCount('external_accounts', 0);
    }

    public function test_an_account_left_of_a_provider_taken_away_can_only_be_removed(): void
    {
        $account = $this->connected(issuer: 'https://gone.example.com');
        config(['openpne.sign_in_providers' => []]);
        $this->logInMember($this->hanako);

        $this->get('/member/config/external-accounts')->assertInertia(fn (Assert $page) => $page
            ->where('rows', [['provider' => null, 'name' => 'gone.example.com', 'account' => ['id' => $account->id, 'label' => 'hanako@example.com', 'connectedAt' => $account->created_at->toIso8601String(), 'lastUsedAt' => null]]]));
        $this->assertTrue(ReauthPurpose::ExternalAccountDisconnect->admits($this->hanako, (string) $account->id));

        $account->delete();
        $this->get('/member/config/external-accounts')->assertRedirect(route('member.config'));
    }

    public function test_the_login_gadget_of_a_new_site_leads_to_each_provider(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $this->seed(GadgetSeeder::class);

        $this->get('/login')->assertOk()->assertSee('href="'.route('login.with', ['provider' => 'company']).'"', false);
    }

    #[DataProvider('surfaces')]
    public function test_the_login_page_leads_to_each_provider_that_is_set_up(string $surface): void
    {
        config(['openpne.surface_mode' => $surface.'_only', 'openpne.sign_in_providers.google' => ['client_id' => 'x']]);

        $page = $this->get('/login')->assertOk();
        $surface === 'classic'
            ? $page->assertSee('href="'.route('login.with', ['provider' => 'company']).'"', false)->assertDontSee('/login/with/google')
            : $page->assertInertia(fn (Assert $inertia) => $inertia->where('providers', [['key' => 'company', 'name' => 'Example']]));
    }

    public function test_the_check_tells_which_provider_cannot_be_used(): void
    {
        config(['openpne.sign_in_providers' => ['company' => config('openpne.sign_in_providers.company'), 'line' => ['client_id' => 'x'], 'my idp' => []]]);
        $this->queueMetadata();

        $found = app(SettingsCheck::class)->signInProviders();
        $this->assertSame([Verdict::Ok, Verdict::Fail, Verdict::Fail], array_column($found, 'verdict'));
    }
}
