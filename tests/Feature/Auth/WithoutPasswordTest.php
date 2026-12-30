<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\WaysIn;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\RegistrationLinkUnusable;
use App\Features\Auth\RegistrationTokenSource;
use App\Features\Notifications\NotificationKindLabel;
use App\Models\AdminRoleInvite;
use App\Models\ExternalAccount;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Notifications\Auth\RegistrationLinkNotification;
use App\Notifications\Member\MfaCodesPausedNotification;
use App\Notifications\Member\NewBrowserLoginNotification;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\FakesSignInProvider;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;

/** docs/internals/security.md, "Without a password". */
class WithoutPasswordTest extends TestCase
{
    use FakesSignInProvider;
    use RefreshDatabase;

    private const TOTP = 'JBSWY3DPEHPK3PXP';

    private Member $hanako;

    private ExternalAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpProvider();
        Member::factory()->create(['id' => 1]);
        $this->hanako = Member::factory()->create(['email' => 'hanako@example.com', 'locale' => 'en']);
        $this->hanako->forceFill(['password' => null])->save();
        $this->account = $this->connected();
        $this->app->setLocale('en');
        $this->withHeader('Accept-Language', 'en');
        config(['openpne.surface_mode' => 'modern_only']);
    }

    /** @param array<string, mixed> $claims */
    private function through(string $url, array $claims = []): TestResponse
    {
        if ($this->outboundRequests === []) {
            $this->queueMetadata();
        }

        return $this->comeBack($this->leave($this->get($url)), $claims);
    }

    /** @param array<string, mixed> $claims */
    private function confirm(string $purpose, ?string $subject = null, array $claims = []): TestResponse
    {
        return $this->through(route('member.reauth.external', ['provider' => 'company', 'purpose' => $purpose, 'subject' => $subject]), $claims + ['auth_time' => now()->getTimestamp()]);
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    private function someoneNew(array $claims = []): array
    {
        return $claims + ['sub' => 'sub-of-jiro', 'email' => 'jiro@example.com'];
    }

    // The identity check

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['classic' => ['classic'], 'modern' => ['modern']];
    }

    #[DataProvider('surfaces')]
    public function test_a_sign_in_made_anew_at_the_provider_opens_the_form(string $surface): void
    {
        config(['openpne.surface_mode' => $surface.'_only']);
        $this->logInMember($this->hanako);
        $check = route('member.reauth.show', ['purpose' => 'email-change']);
        if ($surface === 'classic') {
            $this->get($check)->assertOk()->assertSee('Confirm with Example')->assertDontSee('name="current_password"', false);
        }

        $this->queueMetadata();
        $sent = $this->leave($this->get(route('member.reauth.external', ['provider' => 'company', 'purpose' => 'email-change'])));
        $this->assertSame('0', $sent['max_age']);
        $this->comeBack($sent, ['auth_time' => now()->getTimestamp()])->assertRedirect($surface === 'classic' ? $check : route('member.config.email.edit'));

        $surface === 'classic'
            ? $this->get($check)->assertOk()->assertSee('You signed in with Example just now.')
            : $this->get('/member/config/email')->assertInertia(fn (Assert $page) => $page
                ->where('reauth.external.confirmed', ['purpose' => 'email-change', 'subject' => null, 'name' => 'Example'])
                ->hasFlash('reauthReturned.purpose', 'email-change'));

        $grant = $this->postJson('/member/reauth/email-change')->assertCreated()->json('grant');
        Notification::fake();
        $this->post('/member/config/email', ['new_email' => 'new@example.com', 'reauth_grant' => $grant])->assertSessionHasNoErrors();
        // One proof, one check.
        $this->postJson('/member/reauth/email-change')->assertUnprocessable()->assertJsonValidationErrorFor('current_password');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function signInsThatProveNothing(): array
    {
        return [
            'an old one' => [['auth_time' => time() - 3600], 'Example did not have you sign in again.'],
            'no word of when' => [['auth_time' => null], 'Example does not say when you signed in there'],
            'another account' => [['sub' => 'sub-of-somebody'], 'That is not the Example account you sign in here with.'],
        ];
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('signInsThatProveNothing')]
    public function test_a_sign_in_that_is_not_the_members_or_not_new_confirms_nothing(array $claims, string $said): void
    {
        $this->logInMember($this->hanako);

        $this->confirm('email-change', claims: $claims)->assertRedirect(route('member.config.email.edit'));
        $this->assertStringContainsString($said, (string) session('error'));
        $this->postJson('/member/reauth/email-change')->assertUnprocessable();
    }

    public function test_an_ordinary_sign_in_confirms_nothing(): void
    {
        $this->through('/login/with/company', ['auth_time' => now()->getTimestamp()])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($this->hanako, 'member');

        $this->postJson('/member/reauth/email-change')->assertUnprocessable();
    }

    public function test_a_proof_serves_one_purpose_and_target_for_a_few_minutes(): void
    {
        $this->logInMember($this->hanako);
        $this->confirm('email-change');

        $this->postJson('/member/reauth/password-change')->assertUnprocessable();
        $this->travel(6)->minutes();
        $this->postJson('/member/reauth/email-change')->assertUnprocessable();
    }

    public function test_a_proof_ends_with_the_login_the_account_and_a_password(): void
    {
        foreach ([
            fn () => $this->hanako->forceFill(['password' => Hash::make('a-long-secret-of-hers')])->save(),
            fn () => $this->account->delete(),
        ] as $change) {
            $this->logInMember($this->hanako->fresh());
            $this->confirm('email-change');
            $change();
            $this->app['auth']->forgetGuards();
            $this->assertNotSame(201, $this->postJson('/member/reauth/email-change')->status());
            $this->hanako->forceFill(['password' => null])->save();
        }

        $this->connected();
        $this->logInMember($this->hanako->fresh());
        $this->confirm('email-change');
        $this->logInMember($this->hanako->fresh());
        $this->postJson('/member/reauth/email-change')->assertUnprocessable();
    }

    public function test_a_trip_begun_by_one_login_ends_nowhere_under_another(): void
    {
        $this->logInMember($this->hanako);
        $this->queueMetadata();
        $sent = $this->leave($this->get('/member/reauth/with/company?purpose=email-change'));
        $this->logInMember($this->hanako);

        $this->comeBack($sent, ['auth_time' => now()->getTimestamp()])->assertRedirect('/login');
        $this->assertGuest('member');
    }

    public function test_the_authenticator_app_is_asked_for_beside_it_and_a_wrong_code_keeps_the_proof(): void
    {
        $this->hanako->forceFill(['two_factor_secret' => encrypt(self::TOTP), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => encrypt('["one-code"]')])->save();
        $this->logInMember($this->hanako);
        $this->confirm('email-change');

        $this->postJson('/member/reauth/email-change')->assertJsonValidationErrorFor('code');
        $this->postJson('/member/reauth/email-change', ['code' => '000000'])->assertJsonValidationErrorFor('code');
        $this->postJson('/member/reauth/email-change', ['code' => app(Google2FA::class)->getCurrentOtp(self::TOTP)])->assertCreated();
    }

    public function test_a_code_without_the_account_is_not_enough(): void
    {
        $this->hanako->forceFill(['two_factor_secret' => encrypt(self::TOTP), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => encrypt('["one-code"]')])->save();
        $this->logInMember($this->hanako);

        $this->postJson('/member/reauth/email-change', ['code' => app(Google2FA::class)->getCurrentOtp(self::TOTP)])->assertJsonValidationErrorFor('current_password');
        $this->post('/member/config/mfa/disable', ['recovery_code' => 'one-code'])->assertSessionHasErrors('current_password');
        $this->assertSame(['one-code'], $this->hanako->fresh()?->recoveryCodes());
    }

    public function test_an_operation_the_check_runs_takes_the_proof(): void
    {
        $this->hanako->forceFill(['two_factor_secret' => encrypt(self::TOTP), 'two_factor_confirmed_at' => now(), 'two_factor_recovery_codes' => encrypt('["one-code"]')])->save();
        $this->logInMember($this->hanako);
        $this->confirm('mfa-disable')->assertRedirect(route('member.config.mfa.edit'));

        $this->post('/member/config/mfa/disable', ['recovery_code' => 'one-code'])->assertSessionHasNoErrors();
        $this->assertFalse($this->hanako->fresh()?->hasEnabledTwoFactorAuthentication());
    }

    public function test_a_member_with_a_password_gives_that(): void
    {
        $this->hanako->forceFill(['password' => Hash::make('a-long-secret-of-hers')])->save();
        $this->logInMember($this->hanako);

        $this->get('/member/reauth/with/company?purpose=email-change')->assertNotFound();
        $this->get('/member/config/email')->assertInertia(fn (Assert $page) => $page->where('reauth.external', null));
    }

    public function test_an_administrator_opens_the_panel_with_it(): void
    {
        $this->hanako->forceFill(['admin_granted_at' => now(), 'admin_generation' => 1])->save();
        $this->through('/login/with/company');
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));

        $this->confirm('admin-entry')->assertRedirect(route('member.admin_entry'));
        $this->post('/member/admin-entry')->assertRedirect(url('/admin'));
        $this->get('/admin')->assertOk();
    }

    // The ways in

    public function test_the_last_way_in_stays(): void
    {
        $this->logInMember($this->hanako);
        $id = (string) $this->account->id;
        $this->assertFalse(ReauthPurpose::ExternalAccountDisconnect->admits($this->hanako, $id));
        $this->get('/member/config/external-accounts')->assertInertia(fn (Assert $page) => $page->where('rows.0.account.onlyWayIn', true));
        $this->post("/member/config/external-accounts/{$id}/disconnect")->assertSessionHas('error', 'This is your only way to sign in. Set a password first, or add another way.');

        $passkey = $this->hanako->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        $this->assertTrue(ReauthPurpose::ExternalAccountDisconnect->admits($this->hanako, $id));
        $this->assertTrue(ReauthPurpose::PasskeyRemove->admits($this->hanako, (string) $passkey->getKey()));

        $this->account->delete();
        $this->assertFalse(ReauthPurpose::PasskeyRemove->admits($this->hanako, (string) $passkey->getKey()));
        $this->hanako->forceFill(['password' => Hash::make('a-long-secret-of-hers')])->save();
        $this->assertTrue(ReauthPurpose::PasskeyRemove->admits($this->hanako, (string) $passkey->getKey()));
    }

    public function test_the_last_passkey_is_kept_by_the_operation_itself(): void
    {
        $passkey = $this->hanako->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        config(['openpne.sign_in_providers' => []]);
        $this->logInMember($this->hanako);
        PasskeyProof::issue($this->app['session.store'], $this->hanako, ReauthPurpose::PasskeyRemove, (string) $passkey->getKey());

        $this->delete('/member/config/passkeys/'.$passkey->getKey())->assertSessionHasErrors(['current_password' => 'This is your only way to sign in. Set a password first, or add another way.']);
        $this->assertNotNull($passkey->fresh());
    }

    public function test_a_first_password_leaves_the_account_it_was_confirmed_with_and_no_other(): void
    {
        $other = $this->connected('elsewhere', issuer: 'https://other.example.com');
        $this->logInMember($this->hanako);
        $this->get('/member/config/password')->assertInertia(fn (Assert $page) => $page->where('hasPassword', false));
        $this->confirm('password-change');
        $grant = $this->postJson('/member/reauth/password-change')->assertCreated()->json('grant');

        $this->post('/member/config/password', ['password' => 'a-long-secret-of-hers', 'password_confirmation' => 'a-long-secret-of-hers', 'reauth_grant' => $grant])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('a-long-secret-of-hers', (string) $this->hanako->fresh()?->password));
        $this->assertNotNull($this->account->fresh());
        $this->assertNull($other->fresh());

        // The device goes on signed in, and the next check asks for the password.
        $this->app['auth']->forgetGuards();
        $this->get('/member/config/password')->assertOk()->assertInertia(fn (Assert $page) => $page->where('hasPassword', true)->where('reauth.external', null));
        $this->postJson('/member/reauth/password-change', ['current_password' => 'a-long-secret-of-hers'])->assertCreated();
    }

    public function test_a_first_password_confirmed_otherwise_leaves_no_account_connected(): void
    {
        $this->logInMember($this->hanako);
        $this->confirm('email-change');
        $this->postJson('/member/reauth/email-change')->assertCreated();

        $phone = FakeAuthenticator::forApp();
        $options = app(GenerateRegistrationOptions::class)($this->hanako);
        app(StorePasskey::class)($this->hanako, 'phone', WebAuthn::fromJson((string) json_encode($phone->attest(WebAuthn::toBrowserArray($options))), PublicKeyCredential::class), $options);
        $asked = $this->getJson('/member/reauth/passkey/options?purpose=password-change')->assertOk()->json('options');
        $grant = $this->postJson('/member/reauth/passkey', ['credential' => $phone->assert($asked)])->assertCreated()->json('grant');

        $this->post('/member/config/password', ['password' => 'a-long-secret-of-hers', 'password_confirmation' => 'a-long-secret-of-hers', 'reauth_grant' => $grant])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('external_accounts', 0);
    }

    public function test_one_account_under_two_names_of_its_provider_is_still_the_last(): void
    {
        config(['openpne.sign_in_providers.again' => ['name' => 'Again'] + config('openpne.sign_in_providers.company')]);

        $this->assertTrue(WaysIn::isLastAccount($this->hanako, $this->account));
    }

    public function test_the_notice_of_paused_codes_does_not_speak_of_a_password(): void
    {
        $notice = new MfaCodesPausedNotification('en');

        $this->assertStringNotContainsString('knows your password', (string) $notice->toMail($this->hanako)->render());
        $this->assertStringContainsString('your Example account', NotificationKindLabel::accountSecurity($notice->toArray($this->hanako)));
        $this->hanako->forceFill(['password' => 'a-long-secret-of-hers'])->save();
        $this->assertStringContainsString('knows your password', (string) $notice->toMail($this->hanako)->render());
    }

    public function test_the_notice_of_a_new_device_says_to_secure_the_account_there_first(): void
    {
        $notice = new NewBrowserLoginNotification(0, 'Chrome (Windows)', 'en');

        $this->assertStringContainsString('the account you sign in with (Example)', (string) $notice->toMail($this->hanako)->render());
        $this->assertStringContainsString('secure your Example account', NotificationKindLabel::accountSecurity($notice->toArray($this->hanako)));

        $this->hanako->forceFill(['password' => 'a-long-secret-of-hers'])->save();
        $this->assertStringContainsString('Change your password now.', (string) $notice->toMail($this->hanako)->render());
        $this->assertStringContainsString('change your password', NotificationKindLabel::accountSecurity($notice->toArray($this->hanako)));
    }

    // Registering

    public function test_someone_new_registers_on_an_open_site_with_the_account_alone(): void
    {
        $this->through('/login/with/company', $this->someoneNew());
        $url = $this->app['session.store']->get('registration.external')['form'];
        $this->get($url)->assertInertia(fn (Assert $page) => $page->component('auth/register-complete')->where('email', 'jiro@example.com')->where('external.account.label', 'jiro@example.com')->where('external.providers', []));

        Notification::fake();
        $this->post($url, ['name' => 'Jiro', 'with_account' => true])->assertSessionHasNoErrors()->assertRedirect(route('home'));
        $jiro = Member::where('email', 'jiro@example.com')->sole();
        $this->assertNull($jiro->password);
        $this->assertAuthenticatedAs($jiro, 'member');
        $this->assertSame((int) $jiro->id, ExternalAccount::where('label', 'jiro@example.com')->sole()->member_id);
        $this->assertDatabaseCount('registration_tokens', 0);

        Auth::guard('member')->logout();
        $this->through('/login/with/company', $this->someoneNew())->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($jiro, 'member');
    }

    public function test_no_other_mode_lets_someone_new_in(): void
    {
        foreach (['invite', 'admin_only', 'closed'] as $mode) {
            $this->setSnsSetting(SnsSettingKey::RegistrationMode, $mode);
            $this->through('/login/with/company', $this->someoneNew())->assertRedirect('/login');
        }
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_an_address_the_provider_did_not_confirm_goes_through_the_mail(): void
    {
        foreach ([['email_verified' => false], ['email_verified' => null], ['email' => null]] as $claims) {
            $said = $this->through('/login/with/company', $this->someoneNew($claims))->assertRedirect(route('register'))->getSession()->get('status');
            // They may be a member who has not connected it yet.
            $this->assertStringContainsString('If you are already a member, do not register again', $said);
            $this->assertStringContainsString('enter your email address first', $said);
        }
        $this->assertDatabaseCount('registration_tokens', 0);
        $this->get('/register')->assertInertia(fn (Assert $page) => $page->where('providers.0.name', 'Example'));
    }

    public function test_an_address_of_a_member_connects_nothing_and_registers_nobody(): void
    {
        $this->through('/login/with/company', $this->someoneNew(['email' => 'hanako@example.com']))->assertRedirect('/login')
            ->assertSessionHas('error', 'A member has the address hanako@example.com already. If that is you, sign in here first, then connect the account under "External accounts" in the settings.');
        $this->assertDatabaseCount('registration_tokens', 0);
        $this->assertDatabaseCount('external_accounts', 1);
    }

    public function test_an_administrators_invitation_waits_for_its_mail(): void
    {
        AdminRoleInvite::create(['email' => 'jiro@example.com', 'expires_at' => now()->addDay()->getTimestamp(), 'created_at' => now()]);

        $this->through('/login/with/company', $this->someoneNew())->assertRedirect(route('register'));
        $this->assertDatabaseCount('registration_tokens', 0);
        // One made while the link is being issued, too.
        try {
            app(IssueRegistrationToken::class)->unmailedToken('jiro@example.com', RegistrationTokenSource::Selfservice, toMailbox: true);
            $this->fail('issued');
        } catch (RegistrationLinkUnusable) {
            $this->assertDatabaseCount('registration_tokens', 0);
        }
    }

    public function test_a_personal_invitation_is_left_as_it_was_mailed(): void
    {
        $token = Str::random(40);
        RegistrationToken::create(['email' => 'jiro@example.com', 'token' => hash('sha256', $token), 'source' => 'member_invite', 'inviter_id' => 1, 'created_at' => now()]);

        $this->through('/login/with/company', $this->someoneNew())->assertRedirect(route('register'))->assertSessionHas('status', 'You have an invitation to jiro@example.com already. Open the link in it, and register with Example there.');
        $this->get(route('register.form', ['token' => $token]))->assertOk();

        // Whoever owns the address needs no mail, and is still the one who was invited.
        config(['openpne.sign_in_providers.company.owns_addresses' => true]);
        $this->through('/login/with/company', $this->someoneNew());
        $this->assertSame(RegistrationTokenSource::MemberInvite, RegistrationToken::where('email', 'jiro@example.com')->sole()->source);
        $this->post($this->app['session.store']->get('registration.external')['form'], ['name' => 'Jiro', 'with_account' => true])->assertRedirect(route('home'));
        $this->assertSame(1, Member::where('email', 'jiro@example.com')->sole()->inviter_id);
    }

    public function test_a_second_tab_goes_on_with_the_form_of_the_first(): void
    {
        $first = $this->through('/login/with/company', $this->someoneNew())->headers->get('Location');

        $this->assertSame($first, $this->through('/login/with/company', $this->someoneNew())->headers->get('Location'));
        $this->get((string) $first)->assertOk();
    }

    public function test_no_link_makes_a_member_a_second_one(): void
    {
        $token = Str::random(40);
        RegistrationToken::create(['email' => 'private@example.net', 'token' => hash('sha256', $token), 'source' => 'member_invite', 'inviter_id' => 1, 'created_at' => now()]);
        $link = InviteLink::create(['member_id' => 1, 'token' => Str::random(24), 'without_email' => true, 'max_uses' => 3, 'expires_at' => now()->addDay(), 'created_at' => now()]);

        foreach (['register='.$token, 'invite='.$link->token] as $from) {
            $this->through('/login/with/company?'.$from, $this->someoneNew(['email' => 'hanako@example.com']))->assertRedirect('/login')->assertSessionHas('error');
            $this->assertFalse($this->app['session.store']->has('registration.external'));
        }
    }

    public function test_the_mailed_link_registers_with_an_account_of_another_address(): void
    {
        Notification::fake();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $token = Str::random(40);
        RegistrationToken::create(['email' => 'jiro@example.com', 'token' => hash('sha256', $token), 'source' => 'member_invite', 'inviter_id' => 1, 'created_at' => now()]);
        $form = route('register.form', ['token' => $token]);
        $this->get($form)->assertInertia(fn (Assert $page) => $page->where('external.account', null)->where('external.providers.0.url', route('login.with', ['provider' => 'company', 'register' => $token])));

        $this->through('/login/with/company?register='.$token, $this->someoneNew(['email' => 'private@example.net']))->assertRedirect($form);
        // Without the mark of the form drawn with it, a password is asked for as ever.
        $this->post($form, ['name' => 'Jiro'])->assertSessionHasErrors('password');
        $this->post($form, ['name' => 'Jiro', 'with_account' => true])->assertRedirect(route('home'));

        $this->assertNull(Member::where('email', 'jiro@example.com')->sole()->password);
    }

    public function test_the_account_is_dropped_for_a_password_and_serves_no_other_form(): void
    {
        $this->through('/login/with/company', $this->someoneNew());
        $form = $this->app['session.store']->get('registration.external')['form'];
        $token = Str::random(40);
        RegistrationToken::create(['email' => 'saburo@example.com', 'token' => hash('sha256', $token), 'source' => 'self', 'created_at' => now()]);
        $this->get(route('register.form', ['token' => $token]))->assertInertia(fn (Assert $page) => $page->where('external.account', null));
        $this->post(route('register.form', ['token' => $token]), ['name' => 'Saburo', 'with_account' => true])->assertSessionHasErrors('password');

        $this->get($form.'?password=1')->assertInertia(fn (Assert $page) => $page->where('external.account', null));
        $this->post($form, ['name' => 'Jiro', 'with_account' => true])->assertRedirect($form)->assertSessionHasErrors('password');
        $this->assertSame(0, Member::where('name', 'Jiro')->count());
    }

    #[DataProvider('surfaces')]
    public function test_an_invite_link_without_an_address_registers_with_it(string $surface): void
    {
        config(['openpne.surface_mode' => $surface.'_only']);
        $this->setSnsSetting(SnsSettingKey::RegisterWithoutEmail, true);
        $this->setSnsSetting(SnsSettingKey::CaptchaEnabled, false);
        $link = InviteLink::create(['member_id' => 1, 'token' => Str::random(24), 'without_email' => true, 'max_uses' => 3, 'expires_at' => now()->addDay(), 'created_at' => now()]);
        $page = route('invite_link.show', ['token' => $link->token]);
        $this->get($page)->assertOk();

        $this->through('/login/with/company?invite='.$link->token, $this->someoneNew(['email' => null]))->assertRedirect($page);
        $shown = $this->get($page)->assertOk();
        if ($surface === 'classic') {
            $shown->assertSee('You will sign in with your Example account.')->assertDontSee('name="password"', false);
        }
        $this->post("/invite/{$link->token}/join", ['name' => 'Jiro', 'login_id' => 'jiro', 'with_account' => true])->assertSessionHasNoErrors();

        $jiro = Member::where('login_id', 'jiro')->sole();
        $this->assertNull($jiro->password);
        $this->assertAuthenticatedAs($jiro, 'member');
        $this->assertTrue(ExternalAccount::where('member_id', $jiro->id)->exists());
    }

    public function test_an_invite_link_that_asks_for_an_address_takes_the_confirmed_one(): void
    {
        Notification::fake();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $link = InviteLink::create(['member_id' => 1, 'token' => Str::random(24), 'without_email' => false, 'max_uses' => 3, 'expires_at' => now()->addDay(), 'created_at' => now()]);

        $this->through('/login/with/company?invite='.$link->token, $this->someoneNew());
        $this->assertSame($link->id, RegistrationToken::where('email', 'jiro@example.com')->sole()->invite_link_id);
        $this->post($this->app['session.store']->get('registration.external')['form'], ['name' => 'Jiro', 'with_account' => true])->assertRedirect(route('home'));
        $this->assertSame(1, Member::where('email', 'jiro@example.com')->sole()->inviter_id);
        $this->assertSame(1, $link->fresh()?->uses);

        Auth::guard('member')->logout();
        $this->through('/login/with/company?invite='.$link->token, $this->someoneNew(['sub' => 'x', 'email_verified' => false]))->assertRedirect(route('invite_link.show', ['token' => $link->token]));
        Notification::assertNotSentTo(Member::all(), RegistrationLinkNotification::class);
    }

    public function test_an_account_a_member_has_registers_nobody_even_when_it_is_connected_meanwhile(): void
    {
        $token = Str::random(40);
        RegistrationToken::create(['email' => 'jiro@example.com', 'token' => hash('sha256', $token), 'source' => 'self', 'created_at' => now()]);
        $form = route('register.form', ['token' => $token]);
        $this->through('/login/with/company?register='.$token)->assertRedirect($form)->assertSessionHas('error');

        $this->through('/login/with/company?register='.$token, $this->someoneNew())->assertRedirect($form);
        $this->connected('sub-of-jiro', Member::find(1));
        $this->post($form, ['name' => 'Jiro', 'with_account' => true])->assertRedirect('/login')->assertSessionHas('error', 'A member has this account already. Sign in with it here.');
        $this->assertSame(0, Member::where('email', 'jiro@example.com')->count());
        $this->assertGuest('member');
    }
}
