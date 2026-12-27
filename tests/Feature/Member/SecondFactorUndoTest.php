<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\ForceChangeMemberEmail;
use App\Features\Member\Actions\UndoSecondFactor;
use App\Features\Member\UndoableRegistrations;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Models\SecondFactorUndo;
use App\Models\Vendor\Passkey;
use App\Notifications\Member\MfaEnabledNotification;
use App\Notifications\Member\PasskeyRegisteredNotification;
use App\Notifications\Member\SecondFactorUndoneNotification;
use App\Support\Housekeeping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Inertia\Testing\AssertableInertia;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\Uid\Uuid;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

/** Pins docs/internals/security.md, "Taking back a registration". */
class SecondFactorUndoTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private const NEW_PASSWORD = 'a-fresh-strong-password';

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureSecurityLog();
        Notification::fake();
        $this->app->setLocale('en'); // the requests' own, so that a text compared is the one shown
        $this->member = Member::factory()->create();
    }

    /** @return array{Passkey, string} the passkey and the raw token its mail carried */
    private function registerPasskey(?FakeAuthenticator $authenticator = null): array
    {
        $authenticator ??= FakeAuthenticator::forApp();
        $fresh = $this->member->fresh();
        $proof = ['current_password' => 'password'];
        if ($fresh->hasEnabledTwoFactorAuthentication() || $fresh->passkeys()->exists()) {
            $proof['recovery_code'] = $fresh->recoveryCodes()[0];
        }
        $reply = $this->logInMember($fresh)->postJson('/member/reauth/passkey-add', $proof)->assertCreated();
        $this->postJson('/member/config/passkeys', [
            'credential' => $authenticator->attest((array) $reply->json('options')), 'reauth_grant' => $reply->json('grant'),
        ])->assertOk();

        return [Passkey::where('credential_id', $authenticator->credentialId())->firstOrFail(), $this->mailedToken(PasskeyRegisteredNotification::class)];
    }

    private function setUpApp(): string
    {
        $fresh = $this->member->fresh();
        $proof = ['current_password' => 'password', 'subject' => (string) (int) $fresh->mfa_setup_version];
        if ($fresh->passkeys()->exists()) {
            $proof['recovery_code'] = $fresh->recoveryCodes()[0];
        }
        $grant = $this->logInMember($fresh)->postJson('/member/reauth/mfa-setup', $proof)->assertCreated()->json('grant');
        $this->post('/member/config/mfa/confirm', [
            'code' => app(Google2FA::class)->getCurrentOtp(decrypt($this->member->fresh()->two_factor_secret)), 'reauth_grant' => $grant,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($this->member->fresh()->hasEnabledTwoFactorAuthentication());

        return $this->mailedToken(MfaEnabledNotification::class);
    }

    /** @param  class-string  $class */
    private function mailedToken(string $class): string
    {
        return Notification::sent(new AnonymousNotifiable, $class)->last()->rawUndoToken;
    }

    private function url(string $token): string
    {
        return "/member/config/second-factor/undo/{$token}";
    }

    private function asGuest(): void
    {
        $this->freshRequestState();
        $this->flushSession();
    }

    private function assertNothingToUndo(string $token): void
    {
        $status = __('This link no longer cancels anything: it was already used, has expired, what it was for is already removed, or the email address has changed. If you can no longer log in, contact the site administrator.');
        $this->get($this->url($token))->assertRedirect(route('login'))->assertSessionHas('status', $status);
        $this->post($this->url($token))->assertRedirect(route('login'))->assertSessionHas('status', $status);
    }

    public function test_the_registration_mails_name_the_page_and_go_to_the_address_held_then(): void
    {
        [, $passkeyToken] = $this->registerPasskey();
        $appToken = $this->setUpApp();

        foreach ([PasskeyRegisteredNotification::class => $passkeyToken, MfaEnabledNotification::class => $appToken] as $class => $token) {
            Notification::assertSentOnDemand($class, fn ($n, $channels, AnonymousNotifiable $to): bool => $to->routes === ['mail' => $this->member->email]
                && str_contains($this->renderMailText($n->toMail($to)), route('member.second-factor.undo', ['token' => $token])));
        }
        $this->assertDatabaseMissing('second_factor_undos', ['token_hash' => $passkeyToken]);
    }

    public function test_opening_the_page_lists_the_registration_and_changes_nothing(): void
    {
        $authenticator = FakeAuthenticator::forApp();
        $authenticator->aaguid = Uuid::fromString('ea9b8d66-4d01-1d21-3ce4-b6b48cb575d4')->toBinary();
        $this->withHeader('User-Agent', 'Mozilla/5.0 (Windows NT 10.0) Chrome/140.0 Safari/537.36');
        [$passkey, $token] = $this->registerPasskey($authenticator);
        $this->asGuest();

        $this->get($this->url($token))->assertOk()
            ->assertSee(__('Passkey (:name)', ['name' => $passkey->name]))
            ->assertSee('Chrome (Windows)')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertTrue($passkey->exists());
        $this->assertTrue(Hash::check('password', $this->member->fresh()->password));
    }

    public function test_the_modern_page_gets_the_same_list(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        [, $token] = $this->registerPasskey();
        $this->asGuest();

        $this->get($this->url($token))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/second-factor-undo')->has('registrations', 1)->where('registrations.0.label', __('Passkey')));
    }

    public function test_undoing_a_passkey_and_setting_a_new_password(): void
    {
        $authenticator = FakeAuthenticator::forApp();
        [$passkey, $token] = $this->registerPasskey($authenticator);
        $generation = $this->member->fresh()->session_generation;
        PasswordHelp::makeCode($this->member); // by whoever added the passkey
        PasswordHelp::openPage($this->member);
        PasswordHelper::insert(['member_id' => $this->member->id, 'helper_id' => Member::factory()->create()->id, 'created_at' => now(), 'accepted_at' => now()]);
        PasswordHelpRequest::insert(['member_id' => $this->member->id, 'token_hash' => 'x', 'digits' => '123456', 'created_at' => now()]);
        PasswordHelpRequest::insert(['member_id' => Member::factory()->create()->id, 'helper_id' => $this->member->id, 'token_hash' => 'y', 'digits' => '123457', 'created_at' => now(), 'approved_at' => now(), 'usable_at' => now()]);
        $this->get('/member/config')->assertOk();

        // Pressed in the browser that is signed in as the member.
        $this->post($this->url($token))->assertRedirect(route('password.request'))->assertSessionHas('status');

        $this->assertGuest('member');
        $fresh = $this->member->fresh();
        $this->assertFalse($fresh->holdsSecondFactor());
        $this->assertSame([], $fresh->recoveryCodes());
        $this->assertDatabaseCount('password_codes', 0);
        $this->assertDatabaseCount('password_helpers', 0);
        $this->assertDatabaseMissing('password_help_requests', ['stopped_at' => null]);
        $this->assertDatabaseCount('password_pages', 0);
        $this->assertGreaterThan($generation, $fresh->session_generation);
        Notification::assertSentTo($this->member, SecondFactorUndoneNotification::class, fn ($n): bool => str_contains(
            $this->renderMailText($n->toMail($this->member)), route('password.request')));
        $event = $this->assertOneSecurityEvent('passkey.removed');
        $this->assertSame('mail_link', $event['via']);
        $this->assertSame((string) $passkey->getKey(), (string) $event['passkey_id']);

        $this->post('/login', ['email' => $fresh->email, 'password' => 'password'])->assertSessionHasErrors();
        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($this->getJson('/passkeys/login/options')->json('options'))])->assertUnprocessable();
        $this->assertGuest('member');

        $this->post('/reset-password', [
            'token' => Password::broker('members')->createToken($fresh), 'email' => $fresh->email,
            'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors();
        $this->post('/login', ['email' => $fresh->email, 'password' => self::NEW_PASSWORD]);
        $this->assertAuthenticatedAs($fresh, 'member');
    }

    public function test_undoing_an_authenticator_app(): void
    {
        $token = $this->setUpApp();
        $this->asGuest();

        $this->get($this->url($token))->assertOk()->assertSee(__('Authenticator app'));
        $this->post($this->url($token))->assertRedirect(route('password.request'));

        $fresh = $this->member->fresh();
        $this->assertFalse($fresh->holdsSecondFactor());
        $this->assertNull($fresh->two_factor_secret);
        $this->assertSame([], $fresh->recoveryCodes());
        $this->assertSame('mail_link', $this->assertOneSecurityEvent('mfa.disabled')['via']);
    }

    public function test_what_was_registered_later_goes_too_and_what_came_before_stays(): void
    {
        [$first] = $this->registerPasskey();
        [$second, $token] = $this->registerPasskey();
        [$third, $thirdToken] = $this->registerPasskey();
        $appToken = $this->setUpApp();
        $this->asGuest();

        $page = $this->get($this->url($token))->assertOk();
        // Three that go, and the first, named as staying.
        $this->assertSame(4, substr_count((string) $page->getContent(), e(__('Registered: :date', ['date' => '']))));
        $this->post($this->url($token))->assertRedirect(route('password.request'));

        $this->assertTrue($first->exists());
        $this->assertFalse($second->exists() && $second->fresh() !== null);
        $this->assertSame([$first->getKey()], $this->member->passkeys()->pluck('id')->all());
        $this->assertFalse($this->member->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertSame([], $this->member->fresh()->recoveryCodes());
        foreach ([$token, $thirdToken, $appToken] as $spent) {
            $this->assertNothingToUndo($spent);
        }
        // The one before keeps its own link.
        $this->assertSame(1, SecondFactorUndo::where('passkey_id', $first->getKey())->count());
        $this->assertNull($third->fresh());
    }

    public function test_the_link_outlives_its_own_passkey_while_a_later_one_is_held(): void
    {
        [$first, $token] = $this->registerPasskey();
        [$second] = $this->registerPasskey();
        $first->delete();
        $this->asGuest();

        $this->post($this->url($token))->assertRedirect(route('password.request'));
        $this->assertNull($second->fresh());
    }

    public function test_an_authenticator_app_set_up_again_since_is_a_registration_of_its_own(): void
    {
        $token = $this->setUpApp();
        $this->member->fresh()->forceFill(['mfa_setup_version' => 9])->save();
        $this->asGuest();

        $this->assertNothingToUndo($token);
        $this->assertTrue($this->member->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_a_link_with_nothing_left_changes_nothing(): void
    {
        [$passkey, $token] = $this->registerPasskey();
        $passkey->delete();
        $generation = $this->member->fresh()->session_generation;
        $this->asGuest();

        $this->assertNothingToUndo($token);
        $this->assertNothingToUndo(str_repeat('z', 40));
        $this->assertTrue(Hash::check('password', $this->member->fresh()->password));
        $this->assertSame($generation, $this->member->fresh()->session_generation);
    }

    public function test_the_link_works_for_seven_days(): void
    {
        $this->freezeSecond();
        [$passkey, $token] = $this->registerPasskey();
        $this->asGuest();

        $this->travel(7)->days();
        app(Housekeeping::class)->run();
        $this->get($this->url($token))->assertOk();

        $this->travel(1)->second();
        $this->assertNothingToUndo($token);
        $this->assertNotNull($passkey->fresh());
        app(Housekeeping::class)->run();
        $this->assertDatabaseCount('second_factor_undos', 0);
    }

    public function test_a_changed_address_ends_the_links_sent_to_the_old_one(): void
    {
        [$passkey, $token] = $this->registerPasskey();
        app(ForceChangeMemberEmail::class)($this->member, 'moved@example.com');
        $this->asGuest();

        $this->assertNothingToUndo($token);
        $this->assertNotNull($passkey->fresh());
    }

    public function test_a_password_reset_leaves_the_link_working(): void
    {
        [$passkey, $token] = $this->registerPasskey();
        $this->asGuest();
        $this->post('/reset-password', [
            'token' => Password::broker('members')->createToken($this->member->fresh()), 'email' => $this->member->email,
            'password' => self::NEW_PASSWORD, 'password_confirmation' => self::NEW_PASSWORD,
        ])->assertSessionHasNoErrors();

        $this->post($this->url($token))->assertRedirect(route('password.request'));
        $this->assertNull($passkey->fresh());
    }

    public function test_an_identity_check_passed_before_the_undo_registers_nothing_after_it(): void
    {
        [, $token] = $this->registerPasskey();
        $code = $this->member->fresh()->recoveryCodes()[0];
        $reply = $this->logInMember($this->member->fresh())->postJson('/member/reauth/passkey-add', ['current_password' => 'password', 'recovery_code' => $code])->assertCreated();

        app(UndoSecondFactor::class)(UndoableRegistrations::find($token));
        $this->freshRequestState();

        $this->postJson('/member/config/passkeys', [
            'credential' => FakeAuthenticator::forApp()->attest((array) $reply->json('options')), 'reauth_grant' => $reply->json('grant'),
        ])->assertUnauthorized();
        $this->assertSame(0, $this->member->passkeys()->count());
    }

    public function test_a_link_already_looked_up_is_used_once(): void
    {
        [, $token] = $this->registerPasskey();
        $found = UndoableRegistrations::find($token);

        $this->assertNotNull(app(UndoSecondFactor::class)($found));
        $password = $this->member->fresh()->password;
        $this->assertNull(app(UndoSecondFactor::class)($found));
        $this->assertSame($password, $this->member->fresh()->password);
    }

    public function test_the_page_says_so_when_the_one_left_was_registered_later(): void
    {
        $later = __('Whatever was registered later is removed too. If you added one of them yourself, register it again afterwards.');
        [$first, $token] = $this->registerPasskey();
        $this->get($this->url($token))->assertOk()->assertDontSee($later);
        $this->registerPasskey();
        $first->delete();

        $this->get($this->url($token))->assertOk()->assertSee($later);
    }

    public function test_an_earlier_registration_still_open_to_undo_is_named_as_staying(): void
    {
        $stays = __('These were registered earlier and will stay. If you do not recognize them either, use the link in the mail about the oldest one you do not recognize instead of this page.');
        $start = $this->freezeSecond();
        [, $firstToken] = $this->registerPasskey();
        $this->travel(1)->day();
        [, $token] = $this->registerPasskey();
        $this->asGuest();
        $this->get($this->url($firstToken))->assertDontSee($stays);
        $this->get($this->url($token))->assertSee($stays);

        $this->travel(6)->days();
        $this->travel(1)->second();
        $this->get($this->url($token))->assertOk()->assertDontSee($stays);
        $this->travelTo($start);

        $this->post($this->url($token))->assertSessionHas('status', __('The registration has been cancelled and every device logged out. An earlier registration is still there: if you do not recognize it either, cancel it from its own mail first. The previous password no longer works, so please set a new one.'));
        $this->post($this->url($firstToken))->assertRedirect(route('password.request'));
        $this->assertSame(0, $this->member->passkeys()->count());
    }

    public function test_a_signed_in_member_is_told_that_a_link_is_spent(): void
    {
        [$passkey, $token] = $this->registerPasskey();
        $passkey->delete();
        $status = __('This link no longer cancels anything: it was already used, has expired, what it was for is already removed, or the email address has changed. If you can no longer log in, contact the site administrator.');

        $this->followingRedirects()->get($this->url($token))->assertOk()->assertSee($status);
        $this->followingRedirects()->post($this->url($token))->assertOk()->assertSee($status);
    }

    public function test_another_signed_in_member_is_turned_away(): void
    {
        [$passkey, $token] = $this->registerPasskey();
        $this->asGuest();
        $this->logInMember(Member::factory()->create());

        $this->get($this->url($token))->assertRedirect(route('home'));
        $this->post($this->url($token))->assertRedirect(route('home'));
        $this->assertNotNull($passkey->fresh());
    }

    public function test_a_failed_registration_leaves_no_link(): void
    {
        $this->logInMember($this->member)->postJson('/member/config/passkeys', [
            'credential' => FakeAuthenticator::forApp()->attest((array) $this->postJson('/member/reauth/passkey-add', ['current_password' => 'password'])->json('options')),
            'reauth_grant' => $this->grantFor($this->member, ReauthPurpose::EmailChange),
        ])->assertStatus(422);

        $this->assertDatabaseCount('second_factor_undos', 0);
    }
}
