<?php

namespace Tests\Feature\Auth;

use App\Auth\RequireSecondLoginProof;
use App\Features\Auth\PasskeyChallenge;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;

class PasskeyChallengeTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private const CODES = ['first-code-0000', 'second-code-111'];

    private FakeAuthenticator $authenticator;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->captureSecurityLog();
        $this->authenticator = FakeAuthenticator::forApp();
    }

    private function memberWithPasskey(?FakeAuthenticator $authenticator = null): Member
    {
        $member = Member::factory()->create();
        $authenticator ??= $this->authenticator;
        $options = app(GenerateRegistrationOptions::class)($member);
        $credential = WebAuthn::fromJson(json_encode($authenticator->attest(WebAuthn::toBrowserArray($options))), PublicKeyCredential::class);
        app(StorePasskey::class)($member, 'phone', $credential, $options);
        $member->forceFill(['two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(self::CODES))])->save();

        return $member->fresh();
    }

    private function startChallenge(Member $member): void
    {
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/login/passkey');

        $this->assertGuest();
    }

    /** @return array<string, mixed> */
    private function assertion(?FakeAuthenticator $authenticator = null): array
    {
        $options = $this->getJson('/login/passkey/options')->assertOk()->json('options');

        return ($authenticator ?? $this->authenticator)->assert($options);
    }

    /** The first read's copy keeps the old values, so only a read under the proof's lock sees the change. */
    private function changeAfterTheNextRead(Member $member, \Closure $change): void
    {
        $armed = true;
        Member::retrieved(function (Member $read) use ($member, $change, &$armed): void {
            if ($armed && $read->is($member)) {
                $armed = false;
                $change(Member::query()->findOrFail($member->getKey()));
            }
        });
    }

    private function confirmTotp(Member $member): void
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();
    }

    public function test_a_member_without_a_second_factor_signs_in_on_the_password_alone(): void
    {
        $member = Member::factory()->create();

        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/');

        $this->assertAuthenticatedAs($member);
    }

    public function test_a_passkey_holder_is_parked_at_the_passkey_challenge_and_mailed_nothing(): void
    {
        $member = $this->memberWithPasskey();

        $this->startChallenge($member);

        $this->assertNull(session('login.id'));
        $this->assertSame($member->getKey(), session(PasskeyChallenge::SLOT.'.member_id'));
        Notification::assertNothingSent();
    }

    public function test_the_session_holds_neither_the_password_hash_nor_the_address(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);

        $slot = json_encode(session(PasskeyChallenge::SLOT));
        $this->assertStringNotContainsString(json_encode($member->password), $slot);
        $this->assertStringNotContainsString($member->email, $slot);
    }

    public function test_a_confirmed_totp_factor_takes_the_totp_challenge(): void
    {
        $member = $this->memberWithPasskey();
        $this->confirmTotp($member);

        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');

        $this->assertNull(session(PasskeyChallenge::SLOT));
    }

    public function test_the_registered_passkey_completes_the_login(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $sessionIdBefore = session()->getId();
        $tokenBefore = session()->token();

        $this->postJson('/login/passkey', ['credential' => $this->assertion()])
            ->assertOk()
            ->assertJsonPath('redirect', url('/'));

        $this->assertAuthenticatedAs($member);
        $this->assertSessionBindsPassword($member);
        $this->assertIsInt(session(Auth::guard('member')->getName().'_at'));
        $this->assertNull(session(PasskeyChallenge::SLOT));
        $this->assertNull(session(PasskeyChallenge::OPTIONS_SLOT));
        $this->assertNotSame($sessionIdBefore, session()->getId());
        $this->assertNotSame($tokenBefore, session()->token());
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('login.success')['member_id']);
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('passkey.verified')['member_id']);
        $this->assertSame(self::CODES, $member->fresh()->recoveryCodes());
    }

    public function test_another_members_passkey_does_not_pass(): void
    {
        $stranger = FakeAuthenticator::forApp();
        $this->memberWithPasskey($stranger);
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);

        $this->postJson('/login/passkey', ['credential' => $this->assertion($stranger)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('credential');

        $this->assertGuest();
        $event = $this->assertOneSecurityEvent('passkey.failed');
        $this->assertSame((string) $member->getKey(), $event['member_id']);
        $this->assertSame('challenge', $event['via']);
        $this->assertSame($stranger->credentialId(), $event['credential_id']);

        $this->postJson('/login/passkey', ['credential' => $this->assertion()])->assertOk();
        $this->assertAuthenticatedAs($member);
    }

    public function test_an_assertion_without_user_verification_is_refused_in_the_members_language(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $this->authenticator->userVerified = false;
        $this->withSession(['locale' => 'ja']);

        $this->postJson('/login/passkey', ['credential' => $this->assertion()])
            ->assertUnprocessable()
            ->assertJsonPath('errors.credential.0', __('Unable to verify passkey. Please try again.', [], 'ja'));
        $this->assertGuest();
        $this->assertSame('challenge', $this->assertOneSecurityEvent('passkey.failed')['via']);
    }

    public function test_one_challenge_is_answered_once_even_when_the_session_is_rewound(): void
    {
        $stranger = FakeAuthenticator::forApp();
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $options = $this->getJson('/login/passkey/options')->json('options');
        $slots = [PasskeyChallenge::SLOT => session(PasskeyChallenge::SLOT), PasskeyChallenge::OPTIONS_SLOT => session(PasskeyChallenge::OPTIONS_SLOT)];

        $this->postJson('/login/passkey', ['credential' => $stranger->assert($options)])->assertUnprocessable();
        $this->withSession($slots)->postJson('/login/passkey', ['credential' => $this->authenticator->assert($options)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['credential' => __('Passkey verification session expired. Please try again.')]);

        $this->assertGuest();
    }

    public function test_options_older_than_the_challenge_lifetime_are_refused(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $options = $this->getJson('/login/passkey/options')->json('options');
        $this->travel(PasskeyChallenge::TTL_MINUTES * 60 + 1)->seconds();
        $this->withSession([PasskeyChallenge::SLOT => ['expires_at' => now()->addMinute()->getTimestamp()] + session(PasskeyChallenge::SLOT)]);

        $this->postJson('/login/passkey', ['credential' => $this->authenticator->assert($options)])->assertUnprocessable();

        $this->assertGuest();
    }

    public function test_a_recovery_code_completes_the_login_and_is_used_up(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);

        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertRedirect('/');

        $this->assertAuthenticatedAs($member);
        $this->assertSessionBindsPassword($member);
        $this->assertNull(session(PasskeyChallenge::SLOT));
        $this->assertSame([self::CODES[1]], $member->fresh()->recoveryCodes());
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('mfa.recovery_code_used')['member_id']);
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('login.success')['member_id']);
    }

    public function test_a_used_recovery_code_does_not_work_again(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertRedirect('/');
        $this->post('/logout');

        $this->startChallenge($member);
        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertSessionHasErrors('recovery_code');

        $this->assertGuest();
    }

    public function test_a_wrong_recovery_code_is_rejected_and_logged(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);

        $this->from('/login/passkey')->post('/login/passkey/recovery', ['recovery_code' => 'not-a-code-0000'])
            ->assertRedirect('/login/passkey')
            ->assertSessionHasErrors('recovery_code');
        $this->assertMatchesRegularExpression('/id="passkey_challenge_recovery_code"[^>]*autofocus/', (string) $this->withViewErrors(['recovery_code' => 'refused'])->view('auth.passkey-challenge'));

        $this->assertGuest();
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('mfa.failed')['member_id']);
        $this->assertSame(self::CODES, $member->fresh()->recoveryCodes());
    }

    public function test_no_recaller_is_minted(): void
    {
        $member = $this->memberWithPasskey();
        $recaller = Auth::guard('member')->getRecallerName();

        $this->post('/login', ['email' => $member->email, 'password' => 'password', 'remember' => 'on'])
            ->assertCookieMissing($recaller);
        $this->postJson('/login/passkey', ['credential' => $this->assertion()])->assertCookieMissing($recaller);
        $this->post('/logout');

        $this->post('/login', ['email' => $member->email, 'password' => 'password', 'remember' => 'on']);
        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertCookieMissing($recaller);
    }

    public function test_an_expired_challenge_is_refused(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $this->travel(PasskeyChallenge::TTL_MINUTES + 1)->minutes();

        // A flash, not a field error: the Modern login screen shows only its own form's errors.
        $this->get('/login/passkey')
            ->assertRedirect('/login')
            ->assertSessionHas('error', __('This sign-in is no longer valid. Please sign in again.'));
        $this->assertNull(session(PasskeyChallenge::SLOT));
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedRecoveryCodes(): iterable
    {
        yield 'empty' => [''];
        yield 'an array' => [[self::CODES[0]]];
        yield 'too long' => [str_repeat('a', 101)];
    }

    #[DataProvider('malformedRecoveryCodes')]
    public function test_a_malformed_recovery_code_is_refused_before_it_is_tried(mixed $code): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);

        $this->post('/login/passkey/recovery', ['recovery_code' => $code])->assertSessionHasErrors('recovery_code');

        $this->assertGuest();
        $this->assertSame([], $this->securityRecords('mfa.failed'));
        $this->assertSame(self::CODES, $member->fresh()->recoveryCodes());
    }

    public function test_every_step_refuses_without_a_challenge(): void
    {
        $this->get('/login/passkey')->assertRedirect('/login');
        $this->getJson('/login/passkey/options')->assertUnprocessable();
        $this->postJson('/login/passkey', ['credential' => $this->authenticator->assert(['challenge' => 'AAAA', 'rpId' => 'localhost'])])->assertUnprocessable();
        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_the_retired_code_routes_are_gone(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);

        $this->get('/login/code')->assertNotFound();
        foreach (['login.code', 'login.code.store', 'login.code.resend'] as $name) {
            $this->assertNull(Route::getRoutes()->getByName($name));
        }
        $this->post('/login/code', ['code' => '000000'])->assertMethodNotAllowed();
        $this->assertGuest();
    }

    public function test_a_session_left_waiting_on_a_mailed_code_gets_no_further(): void
    {
        $member = $this->memberWithPasskey();
        $mac = fn (string $value): string => hash_hmac('sha256', $value, (string) config('app.key'));
        $this->withSession(['login.code' => [
            'member_id' => $member->getKey(),
            'nonce' => str_repeat('n', 40),
            'hash' => $mac('123456'),
            'password' => $mac((string) $member->password),
            'email' => $mac((string) $member->email),
            'expires_at' => now()->addMinutes(10)->getTimestamp(),
        ]]);
        $assertion = $this->authenticator->assert(WebAuthn::toBrowserArray(app(GenerateVerificationOptions::class)()));

        $this->get('/login/passkey')->assertRedirect('/login');
        $this->getJson('/login/passkey/options')->assertUnprocessable();
        $this->postJson('/login/passkey', ['credential' => $assertion])
            ->assertJsonValidationErrors(['credential' => __('This sign-in is no longer valid. Please sign in again.')]);
        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame(self::CODES, $member->fresh()->recoveryCodes());
    }

    public function test_neither_challenge_accepts_the_others_slot(): void
    {
        $member = $this->memberWithPasskey();

        $this->withSession(['login.id' => $member->getKey()])->get('/login/passkey')->assertRedirect('/login');
        $this->withSession(['login.id' => $member->getKey()])->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertRedirect('/login');
        $this->assertGuest();

        $this->startChallenge($member);
        $this->post('/two-factor-challenge', ['recovery_code' => self::CODES[0]])->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(self::CODES, $member->fresh()->recoveryCodes());
    }

    public function test_the_recovery_post_is_throttled_but_the_render_is_not(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);

        foreach (range(1, 5) as $i) {
            $this->post('/login/passkey/recovery', ['recovery_code' => 'not-a-code-0000'])->assertRedirect();
        }
        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertStatus(429);

        $this->get('/login/passkey')->assertOk();
        $this->assertGuest();
    }

    public function test_a_passkey_sign_in_at_the_login_screen_clears_a_pending_challenge(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);

        $options = $this->getJson('/passkeys/login/options')->json('options');
        $this->postJson('/passkeys/login', ['credential' => $this->authenticator->assert($options)])->assertOk();

        $this->assertAuthenticatedAs($member);
        $this->assertNull(session(PasskeyChallenge::SLOT));
    }

    /** @return iterable<string, array{\Closure(Member): void}> */
    public static function voidingChanges(): iterable
    {
        yield 'banned' => [fn (Member $m) => $m->forceFill(['is_login_rejected' => true])->save()];
        yield 'password changed' => [fn (Member $m) => $m->forceFill(['password' => Hash::make('a-new-password')])->save()];
        yield 'address changed' => [fn (Member $m) => $m->forceFill(['email' => 'moved@example.test'])->save()];
        yield 'every passkey removed' => [fn (Member $m) => $m->passkeys()->delete()];
    }

    #[DataProvider('voidingChanges')]
    public function test_a_change_during_the_challenge_ends_it(\Closure $change): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $slot = session(PasskeyChallenge::SLOT);
        $assertion = $this->assertion();
        $change($member);

        $this->postJson('/login/passkey', ['credential' => $assertion])->assertUnprocessable();
        $this->assertNull(session(PasskeyChallenge::SLOT));
        $this->withSession([PasskeyChallenge::SLOT => $slot])->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertRedirect('/login');
        $this->withSession([PasskeyChallenge::SLOT => $slot])->get('/login/passkey')->assertRedirect('/login');

        $this->assertGuest();
    }

    /** @return iterable<string, array{\Closure(Member): mixed}> */
    public static function changesBetweenTheReadAndTheProof(): iterable
    {
        yield 'banned' => [fn (Member $m) => $m->forceFill(['is_login_rejected' => true])->save()];
        yield 'password changed' => [fn (Member $m) => $m->forceFill(['password' => Hash::make('a-new-password')])->save()];
        yield 'address changed' => [fn (Member $m) => $m->forceFill(['email' => 'moved@example.test'])->save()];
        yield 'authenticator app confirmed' => [fn (Member $m) => $m->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ])->save()];
    }

    #[DataProvider('changesBetweenTheReadAndTheProof')]
    public function test_a_change_committed_before_the_passkey_proof_ends_the_challenge(\Closure $change): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $assertion = $this->assertion();
        $this->changeAfterTheNextRead($member, $change);

        $this->postJson('/login/passkey', ['credential' => $assertion])
            ->assertJsonValidationErrors(['credential' => __('This sign-in is no longer valid. Please sign in again.')]);

        $this->assertGuest();
        $this->assertNull(session(PasskeyChallenge::SLOT));
    }

    #[DataProvider('changesBetweenTheReadAndTheProof')]
    public function test_a_change_committed_before_the_recovery_code_is_spent_ends_the_challenge(\Closure $change): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $this->changeAfterTheNextRead($member, $change);

        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])
            ->assertRedirect('/login')
            ->assertSessionHas('error', __('This sign-in is no longer valid. Please sign in again.'));

        $this->assertGuest();
        $this->assertNull(session(PasskeyChallenge::SLOT));
        $this->assertSame(self::CODES, $member->fresh()->recoveryCodes());
        $this->assertSame([], $this->securityRecords('mfa.failed'));
    }

    public function test_a_totp_factor_confirmed_during_the_challenge_ends_it(): void
    {
        $member = $this->memberWithPasskey();
        $this->startChallenge($member);
        $this->confirmTotp($member);

        $this->post('/login/passkey/recovery', ['recovery_code' => self::CODES[0]])->assertRedirect('/login');

        $this->assertGuest();
    }

    public function test_the_challenge_routes_are_serialised_per_session(): void
    {
        foreach (['login.passkey', 'login.passkey.options', 'login.passkey.store', 'login.passkey.recovery'] as $name) {
            $this->assertNotNull(Route::getRoutes()->getByName($name)->locksFor(), "route [{$name}] lost its session block");
        }
    }

    public function test_starting_either_challenge_drops_the_other_ones_slot(): void
    {
        $totpMember = Member::factory()->create();
        $this->confirmTotp($totpMember);
        $passkeyMember = $this->memberWithPasskey();

        $this->post('/login', ['email' => $totpMember->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->startChallenge($passkeyMember);
        $this->assertNull(session('login.id'));

        $this->post('/login', ['email' => $totpMember->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertNull(session(PasskeyChallenge::SLOT));
    }

    public function test_the_login_pipeline_resolves_the_passkey_rule(): void
    {
        $this->assertTrue(Features::enabled(Features::twoFactorAuthentication()));
        $this->assertInstanceOf(RequireSecondLoginProof::class, app(RedirectsIfTwoFactorAuthenticatable::class));
    }

    public function test_the_challenge_renders_on_both_surfaces(): void
    {
        $this->startChallenge($this->memberWithPasskey());
        $slot = session(PasskeyChallenge::SLOT);

        $this->get('/login/passkey')
            ->assertOk()
            ->assertSee('id="passkeyChallenge"', false)
            ->assertSee('data-passkey-login', false)
            ->assertSee('data-options-url="'.route('login.passkey.options').'"', false)
            ->assertSee('data-submit-url="'.route('login.passkey.store').'"', false)
            ->assertSee('action="'.route('login.passkey.recovery').'"', false)
            ->assertSee('<a href="'.route('login').'">'.__('Back to login').'</a>', false);

        config()->set('openpne.surface_mode', 'modern_default');
        $this->withSession([PasskeyChallenge::SLOT => $slot])->get('/login/passkey')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/passkey-challenge'));
    }
}
