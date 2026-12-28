<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\UndoableRegistrations;
use App\Features\Notifications\NotificationKindLabel;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\ExternalAccount;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\SiteCheck\SettingsCheck;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\FakesSignInProvider;
use Tests\TestCase;

/** docs/internals/security.md, "External sign-in only". */
class ExternalSignInOnlyTest extends TestCase
{
    use ActsAsAdmin;
    use FakesSignInProvider;
    use RefreshDatabase;

    private const SECRET = 'a-long-secret-of-hers';

    private Member $hanako;

    private ExternalAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpProvider();
        Member::factory()->create(['id' => 1]);
        $this->hanako = Member::factory()->create(['email' => 'hanako@example.com', 'locale' => 'en', 'password' => Hash::make(self::SECRET)]);
        $this->account = $this->connected();
        $this->app->setLocale('en');
        $this->withHeader('Accept-Language', 'en');
        config(['openpne.surface_mode' => 'modern_only', 'openpne.external_sign_in_only' => 'true']);
    }

    /** @param array<string, mixed> $claims */
    private function through(string $url, array $claims = []): TestResponse
    {
        if ($this->outboundRequests === []) {
            $this->queueMetadata();
        }

        return $this->comeBack($this->leave($this->get($url)), $claims);
    }

    // Signing in

    public function test_the_login_page_has_the_way_to_the_provider_and_no_other(): void
    {
        $this->get('/login')->assertInertia(fn (Assert $page) => $page->component('auth/login')->where('externalOnly', true)->where('providers.0.name', 'Example'));

        config(['openpne.surface_mode' => 'classic_only']);
        $this->get('/login')->assertOk()->assertSee('Sign in with Example')
            ->assertDontSee('type="password"', false)->assertDontSee('data-passkey-login', false)->assertDontSee('Can not access your account?');

        $this->through('/login/with/company')->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->hanako, 'member');
    }

    /** @return array<string, array{string, string, array<string, string>}> */
    public static function waysAround(): array
    {
        return [
            'the password' => ['post', '/login', ['email' => 'hanako@example.com', 'password' => self::SECRET]],
            'a forgotten password' => ['get', '/forgot-password', []],
            'asking for the mail' => ['post', '/forgot-password', ['email' => 'hanako@example.com']],
            'the mailed link' => ['get', '/reset-password/token', []],
            'a new password' => ['post', '/reset-password', ['email' => 'hanako@example.com', 'token' => 'x', 'password' => self::SECRET, 'password_confirmation' => self::SECRET]],
            'help with a password' => ['get', '/password-help', []],
            'the code on paper' => ['post', '/password-help/code', ['login' => 'hanako@example.com', 'code' => 'x']],
            'a printed page' => ['get', '/password-help/'.'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', []],
        ];
    }

    /** @param array<string, string> $sent */
    #[DataProvider('waysAround')]
    public function test_every_way_that_goes_by_a_password_leads_to_the_provider(string $method, string $url, array $sent): void
    {
        $this->{$method}($url, $sent)->assertRedirect('/login')->assertSessionHas('error', 'Please sign in with Example.');
        $this->assertGuest('member');
    }

    public function test_a_passkey_is_no_first_step(): void
    {
        $this->getJson('/passkeys/login/options')->assertNotFound();
        $this->postJson('/passkeys/login', ['credential' => []])->assertNotFound();
    }

    public function test_the_second_factor_is_still_asked_for(): void
    {
        $this->hanako->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);

        $this->through('/login/with/company')->assertRedirect(route('login.passkey'));
        $this->get('/login/passkey')->assertOk();
        $this->getJson('/login/passkey/options')->assertOk();
        $this->assertGuest('member');
    }

    public function test_without_a_provider_that_can_be_used_nobody_is_shut_out(): void
    {
        config(['openpne.sign_in_providers.company.client_secret' => '']);

        $this->assertFalse(ExternalSignInOnly::inForce());
        $this->assertSame('external_sign_in_only_ignored', app(SettingsCheck::class)->externalSignInOnly()?->message);
        $this->post('/login', ['email' => 'hanako@example.com', 'password' => self::SECRET])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->hanako, 'member');
    }

    /** Begun before the setting was, and finished after it. */
    public function test_a_second_step_after_a_password_goes_no_further(): void
    {
        $this->hanako->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        config(['openpne.external_sign_in_only' => false]);
        $this->post('/login', ['email' => 'hanako@example.com', 'password' => self::SECRET])->assertRedirect(route('login.passkey'));
        $this->get('/login/passkey')->assertOk();

        config(['openpne.external_sign_in_only' => true]);
        foreach (['/login/passkey', '/two-factor-challenge'] as $page) {
            $this->get($page)->assertRedirect('/login')->assertSessionHas('error');
        }
        $this->post('/login/passkey/recovery', ['recovery_code' => 'x'])->assertRedirect('/login');
        $this->post('/two-factor-challenge', ['code' => '123456'])->assertRedirect('/login');
        $this->getJson('/login/passkey/options')->assertNotFound();
        $this->assertGuest('member');
    }

    // The settings

    public function test_the_settings_have_nothing_about_a_password(): void
    {
        $this->hanako->forceFill(['email' => null, 'login_id' => 'hanako'])->save();
        $this->logInMember($this->hanako);
        $this->get('/member/config')->assertInertia(fn (Assert $page) => $page->where('externalOnly', true)->where('form.passwordHelp', false));
        foreach (['/member/config/password', '/member/config/password-help'] as $page) {
            $this->get($page)->assertRedirect(route('member.config'));
        }
        $this->post('/member/config/password', ['password' => 'another-long-secret', 'password_confirmation' => 'another-long-secret'])->assertRedirect(route('member.config'))->assertSessionHas('error');
        $this->assertTrue(Hash::check(self::SECRET, (string) $this->hanako->fresh()?->password));
        foreach ([ReauthPurpose::PasswordChange, ReauthPurpose::PasswordCode] as $purpose) {
            $this->assertFalse($purpose->admits($this->hanako, null));
        }
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('passwordUnprepared', false));

        config(['openpne.surface_mode' => 'classic_only']);
        foreach (['password', 'passwordHelp'] as $category) {
            $this->get('/member/config?category='.$category)->assertOk()->assertDontSee('type="password"', false)->assertDontSee('category=password', false);
        }
        foreach (['passkey', 'mfa', 'devices'] as $category) {
            $this->get('/member/config?category='.$category)->assertOk()->assertDontSee('your password');
        }
    }

    public function test_the_account_answers_an_identity_check_also_for_a_member_with_a_password(): void
    {
        $this->logInMember($this->hanako);
        $this->get('/member/config/email')->assertInertia(fn (Assert $page) => $page->where('reauth.password', false)->where('reauth.external.providers.0.name', 'Example'));
        $this->postJson('/member/reauth/email-change', ['current_password' => self::SECRET])->assertUnprocessable();
        $this->postJson('/member/config/mfa/recovery-codes', ['current_password' => self::SECRET])->assertUnprocessable();

        $this->through(route('member.reauth.external', ['provider' => 'company', 'purpose' => 'email-change']), ['auth_time' => now()->getTimestamp()]);
        $this->postJson('/member/reauth/email-change')->assertCreated();
    }

    /** Someone signed in since before the setting would have no way to connect an account otherwise. */
    public function test_a_member_with_no_account_yet_gives_the_password(): void
    {
        $this->account->delete();
        $this->logInMember($this->hanako);

        $this->get('/member/config/external-accounts')->assertInertia(fn (Assert $page) => $page->where('reauth.password', true));
        $this->post('/member/config/external-accounts/company/connect', ['current_password' => self::SECRET])->assertSessionHasNoErrors();
    }

    public function test_the_last_account_stays_whatever_else_the_member_has(): void
    {
        $passkey = $this->hanako->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        $this->logInMember($this->hanako);

        $this->assertFalse(ReauthPurpose::ExternalAccountDisconnect->admits($this->hanako, (string) $this->account->id));
        $this->post("/member/config/external-accounts/{$this->account->id}/disconnect")->assertSessionHas('error', 'This is your only way to sign in, so it cannot be removed.');
        $this->assertTrue(ReauthPurpose::PasskeyRemove->admits($this->hanako, (string) $passkey->getKey()));
    }

    public function test_taking_back_a_registration_leaves_the_way_in(): void
    {
        $passkey = $this->hanako->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        $token = DB::transaction(fn () => UndoableRegistrations::record($this->hanako, $passkey))->rawToken;

        $this->get('/member/config/second-factor/undo/'.$token)->assertOk();
        $this->post('/member/config/second-factor/undo/'.$token)->assertRedirect('/login')->assertSessionHas('status', 'The registration has been cancelled and every device logged out.');
        $this->assertNotNull($this->account->fresh());
        $this->assertSame(0, $this->hanako->passkeys()->count());
    }

    /** A stranger who got in connected theirs: her address lets her in again, and not them. */
    public function test_taking_back_a_registration_puts_a_strangers_account_out(): void
    {
        config(['openpne.sign_in_providers.company.owns_addresses' => true]);
        $passkey = $this->hanako->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        $token = DB::transaction(fn () => UndoableRegistrations::record($this->hanako, $passkey))->rawToken;
        $this->post('/member/config/second-factor/undo/'.$token)->assertRedirect('/login');
        $this->assertNull($this->account->fresh());

        $this->through('/login/with/company', ['sub' => 'her-own'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->hanako, 'member');
    }

    public function test_a_provider_that_does_not_say_when_sends_nobody_to_a_closed_page(): void
    {
        $this->logInMember($this->hanako);
        $this->through(route('member.reauth.external', ['provider' => 'company', 'purpose' => 'email-change']))
            ->assertSessionHas('error', 'Example does not say when you signed in there, so this site cannot tell that it is you. Use a passkey if you have one. If not, please ask whoever runs this site.');
    }

    // An account that was replaced

    public function test_an_administrator_lets_a_replaced_account_in(): void
    {
        config(['openpne.sign_in_providers.company.owns_addresses' => true]);
        $this->through('/login/with/company', ['sub' => 'made-anew'])->assertRedirect('/login')
            ->assertSessionHas('error', 'You have another Example account connected. Sign in with that one. If you no longer have it, please ask the administrator to disconnect it.');

        $admin = $this->createAdmin();
        $this->actingAsAdmin($admin);
        $this->withoutVite();
        $this->get('/admin/members')->assertInertia(fn (Assert $page) => $page->where('externalOnly', true));
        $this->post("/admin/members/{$this->hanako->id}/disconnect-accounts")->assertSessionHas('status', 'The external accounts of the member were disconnected');
        $this->assertDatabaseHas('admin_operations', ['operation' => 'member.accounts_disconnected', 'member_id' => $this->hanako->id]);
        // Once.
        $this->post("/admin/members/{$this->hanako->id}/disconnect-accounts")->assertSessionHas('error');

        $this->app['auth']->guard('member')->logout();
        $this->through('/login/with/company', ['sub' => 'made-anew'])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->hanako, 'member');
    }

    public function test_an_administrator_does_not_disconnect_what_no_address_would_connect_again(): void
    {
        $this->actingAsAdmin($this->createAdmin());
        $this->withoutVite();
        $this->post("/admin/members/{$this->hanako->id}/disconnect-accounts")->assertSessionHas('error');
        // One without an address would come back as nobody.
        config(['openpne.sign_in_providers.company.owns_addresses' => true]);
        $this->hanako->forceFill(['email' => null, 'login_id' => 'hanako'])->save();
        $this->post("/admin/members/{$this->hanako->id}/disconnect-accounts")->assertSessionHas('error');
        $this->hanako->forceFill(['email' => 'hanako@example.com'])->save();
        config(['openpne.external_sign_in_only' => false]);
        $this->post("/admin/members/{$this->hanako->id}/disconnect-accounts")->assertSessionHas('error');
        $this->assertNotNull($this->account->fresh());
    }

    // Registering

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['classic' => ['classic'], 'modern' => ['modern']];
    }

    #[DataProvider('surfaces')]
    public function test_a_registration_link_waits_for_an_account_and_takes_no_password(string $surface): void
    {
        config(['openpne.surface_mode' => $surface.'_only']);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $token = Str::random(40);
        RegistrationToken::create(['email' => 'jiro@example.net', 'token' => hash('sha256', $token), 'source' => 'admin_invite', 'created_at' => now()]);
        $form = "/register/{$token}";

        if ($surface === 'classic') {
            $this->get($form)->assertOk()->assertSee('Register with Example')->assertDontSee('name="name"', false)->assertDontSee('type="password"', false)->assertDontSee('choose a password');
        }
        $this->post($form, ['name' => 'Jiro', 'password' => self::SECRET, 'password_confirmation' => self::SECRET])->assertRedirect(url($form))->assertSessionHas('error', 'Please sign in with Example.');
        $this->post($form, ['name' => 'Jiro', 'with_account' => '1'])->assertRedirect(url($form))->assertSessionHas('error');
        $this->assertDatabaseMissing('members', ['name' => 'Jiro']);

        $this->through("/login/with/company?register={$token}", ['sub' => 'sub-of-jiro', 'email' => 'jiro@example.net'])->assertRedirect(url($form));
        if ($surface === 'classic') {
            $this->get($form)->assertSee('name="name"', false)->assertSee('Use another account')->assertDontSee('type="password"', false);
        }
        $this->post($form, ['name' => 'Jiro', 'with_account' => '1'])->assertSessionHasNoErrors()->assertRedirect(route('home'));
        $this->assertNull(Member::where('name', 'Jiro')->sole()->password);
    }

    public function test_whoever_registers_without_an_address_is_shown_no_code(): void
    {
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, true);
        $token = Str::random(24);
        InviteLink::create(['member_id' => 1, 'token' => $token, 'max_uses' => 1, 'uses' => 0, 'without_email' => true, 'created_at' => now(), 'expires_at' => now()->addDay()]);

        $this->get("/invite/{$token}")->assertInertia(fn (Assert $page) => $page->component('auth/join')->where('externalOnly', true)->where('mayAskHelp', false));
        $this->through("/login/with/company?invite={$token}", ['sub' => 'sub-of-jiro', 'email' => null])->assertRedirect(url("/invite/{$token}"));
        $this->post("/invite/{$token}/join", ['name' => 'Jiro', 'login_id' => 'jiro', 'with_account' => '1'])->assertSessionHasNoErrors()->assertRedirect(route('home'));
        $this->assertAuthenticatedAs(Member::where('login_id', 'jiro')->sole(), 'member');
    }

    // What the site says

    public function test_no_mail_and_no_notice_speaks_of_a_password(): void
    {
        foreach (['en' => 'password', 'ja' => 'パスワード'] as $locale => $word) {
            $this->app->setLocale($locale);
            foreach ([MailTemplate::MfaEnabled, MailTemplate::PasskeyRegistered, MailTemplate::ExternalAccountConnected, MailTemplate::SecondFactorUndone, MailTemplate::MfaCodesPaused, MailTemplate::MfaLoginCodesPaused, MailTemplate::NewBrowserLogin, MailTemplate::SecondStepFailed] as $template) {
                foreach ([true, false] as $byAddress) {
                    $body = app(MailTemplateService::class)->render($template, $locale, [
                        'external_only' => true, 'provider' => 'Example', 'by_address' => $byAddress, 'undo_url' => 'https://example.test/undo', 'config_url' => 'https://example.test/config',
                        'password_url' => 'https://example.test/pw', 'reset_url' => 'https://example.test/pw', 'login' => ['at' => 'then', 'device' => 'a phone'],
                    ])->body;
                    $this->assertStringNotContainsStringIgnoringCase($word, $body, $template->value);
                    $this->assertStringNotContainsString('/pw', $body, $template->value);
                    $this->assertDoesNotMatchRegularExpression("/\n{3,}/", $body, $template->value);
                }
            }
            foreach (['new_login', 'new_login_external', 'second_step_failed_external', 'external_connected', 'external_connected_by_address', 'joined_by_link', 'address_asked', 'address_added', 'codes_paused', 'codes_paused_external', 'app_added', 'passkey_added'] as $reason) {
                $this->assertStringNotContainsStringIgnoringCase($word, NotificationKindLabel::accountSecurity(['reason' => $reason, 'name' => 'Example', 'device' => 'a phone']), $reason);
            }
        }
    }

    /** Twig takes the line break after a tag that ends a line. */
    public function test_every_address_in_the_mails_stands_on_a_line_of_its_own(): void
    {
        foreach (['en', 'ja'] as $locale) {
            foreach ([MailTemplate::MfaEnabled, MailTemplate::PasskeyRegistered, MailTemplate::ExternalAccountConnected, MailTemplate::SecondFactorUndone, MailTemplate::MfaCodesPaused, MailTemplate::MfaLoginCodesPaused, MailTemplate::NewBrowserLogin, MailTemplate::SecondStepFailed] as $template) {
                foreach ([[true, null], [false, null], [false, 'Example'], [true, 'Example']] as [$only, $provider]) {
                    $body = app(MailTemplateService::class)->render($template, $locale, [
                        'external_only' => $only, 'provider' => $provider, 'by_address' => false, 'undo_url' => 'https://example.test/undo', 'config_url' => 'https://example.test/config',
                        'password_url' => 'https://example.test/pw', 'reset_url' => 'https://example.test/reset', 'login' => ['at' => 'then', 'device' => 'a phone'],
                    ])->body;
                    foreach (explode("\n", $body) as $line) {
                        $this->assertMatchesRegularExpression('#^(?!.*https://example\.test)|^https://example\.test/\w+$#', $line, "{$locale} {$template->value}");
                    }
                    if (str_contains($body, 'https://example.test')) {
                        $this->assertMatchesRegularExpression('#https://example\.test/\w+\n\n#', $body, "{$locale} {$template->value}");
                    }
                }
            }
        }
    }

    public function test_the_check_counts_those_it_shuts_out(): void
    {
        $check = static fn () => app(SettingsCheck::class)->externalSignInOnly();
        // The first member and nobody else has connected nothing.
        $this->assertSame(['external_sign_in_only_shut_out', 1], [$check()?->message, $check()?->replace['count']]);

        config(['openpne.sign_in_providers.company.owns_addresses' => true]);
        $this->assertSame('external_sign_in_only', $check()?->message);

        DB::table('members')->where('id', 1)->update(['email' => null, 'login_id' => 'first']);
        $this->assertSame(1, $check()?->replace['count']);
        config(['openpne.external_sign_in_only' => false]);
        $this->assertNull($check());
    }

    public function test_the_operator_prints_no_page_for_a_password(): void
    {
        $this->artisan('openpne:member:password-page', ['member' => (string) $this->hanako->id])->assertFailed();
        $this->assertDatabaseCount('password_pages', 0);
    }
}
