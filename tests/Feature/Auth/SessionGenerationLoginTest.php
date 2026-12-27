<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Actions\Fortify\ResetMemberPassword;
use App\Auth\Reauth\ReauthProof;
use App\Auth\TwoFactorLoginRequest;
use App\Features\Auth\PasskeyChallenge;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\DeleteMemberPasskey;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Models\Vendor\Passkey;
use Closure;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;

class SessionGenerationLoginTest extends TestCase
{
    use RefreshDatabase;

    private FakeAuthenticator $authenticator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->authenticator = FakeAuthenticator::forApp();
        Route::middleware('web')->get('/_probe/me', fn () => (string) (Auth::guard('member')->id() ?? 'guest'));
    }

    /** The guard is rebuilt, as on a new request, so it reads the login from the session again. */
    private function me(): string
    {
        $this->app['auth']->forgetGuards();

        return (string) $this->get('/_probe/me')->assertOk()->getContent();
    }

    private function revoke(Member $member): void
    {
        Member::whereKey($member->getKey())->increment('session_generation');
    }

    private function withTotp(Member $member): Member
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function otp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->fresh()->two_factor_secret));
    }

    private function withPasskey(Member $member, ?FakeAuthenticator $authenticator = null): Member
    {
        $options = app(GenerateRegistrationOptions::class)($member);
        $credential = WebAuthn::fromJson(json_encode(($authenticator ?? $this->authenticator)->attest(WebAuthn::toBrowserArray($options))), PublicKeyCredential::class);
        app(StorePasskey::class)($member, 'phone', $credential, $options);

        return $member->fresh();
    }

    private function startTotpChallenge(Member $member): void
    {
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
    }

    private function startPasskeyChallenge(Member $member): void
    {
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/login/passkey');
    }

    /** @return array<string, mixed> */
    private function challengeAssertion(): array
    {
        return $this->authenticator->assert($this->getJson('/login/passkey/options')->assertOk()->json('options'));
    }

    /** A member other than the first, which is the primary member and cannot be banned. */
    private function bannable(): Member
    {
        Member::factory()->create();

        return Member::factory()->create();
    }

    private function banAndLift(Member $member): void
    {
        $admin = Member::query()->orderBy('id')->firstOrFail();
        app(RejectMemberLogin::class)($member->fresh(), $admin);
        app(AllowMemberLogin::class)($member->fresh(), $admin);
    }

    private function assertNoTotpChallengeLeft(): void
    {
        $this->assertFalse(session()->has('login.id'));
        $this->assertFalse(session()->has('login.remember'));
        $this->assertFalse(session()->has(TwoFactorLoginRequest::GENERATION));
    }

    // The TOTP challenge.

    public function test_a_password_reset_during_the_totp_challenge_leaves_the_device_a_guest(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);

        app(ResetMemberPassword::class)->reset($member->fresh(), ['token' => Password::broker('members')->createToken($member), 'password' => 'a-brand-new-passphrase', 'password_confirmation' => 'a-brand-new-passphrase']);

        $this->post('/two-factor-challenge', ['code' => $this->otp($member)])->assertRedirect('/login');
        $this->assertSame('guest', $this->me());
        $this->assertNoTotpChallengeLeft();
    }

    public function test_a_ban_during_the_totp_challenge_refuses_it_before_the_login_or_the_recovery_code(): void
    {
        $member = $this->withTotp($this->bannable());
        $codes = $member->recoveryCodes();
        $this->startTotpChallenge($member);
        $loggedIn = false;
        Event::listen(Login::class, function () use (&$loggedIn): void {
            $loggedIn = true;
        });

        Member::whereKey($member->getKey())->update(['is_login_rejected' => true]);

        $this->post('/two-factor-challenge', ['recovery_code' => $codes[0]])->assertRedirect('/login');
        $this->assertFalse($loggedIn);
        $this->assertSame($codes, $member->fresh()->recoveryCodes());
        $this->assertNoTotpChallengeLeft();
    }

    public function test_a_ban_lifted_during_the_totp_challenge_still_refuses_it(): void
    {
        $member = $this->withTotp($this->bannable());
        $this->startTotpChallenge($member);

        $this->banAndLift($member);

        $this->post('/two-factor-challenge', ['code' => $this->otp($member)])->assertRedirect('/login');
        $this->assertSame('guest', $this->me());
    }

    public function test_the_challenge_screen_is_refused_as_the_first_request_after_a_revocation(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);

        $this->revoke($member);

        $this->get('/two-factor-challenge')->assertRedirect('/login');
        $this->assertNoTotpChallengeLeft();
    }

    public function test_the_challenge_post_is_refused_as_the_first_request_after_a_revocation(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);
        $otp = $this->otp($member);

        $this->revoke($member);

        $this->postJson('/two-factor-challenge', ['code' => $otp])->assertUnprocessable();
        $this->assertNoTotpChallengeLeft();
        $this->assertSame('guest', $this->me());
    }

    public function test_an_authenticator_app_removed_during_the_challenge_refuses_it(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);
        $otp = $this->otp($member);

        Member::whereKey($member->getKey())->update(['two_factor_confirmed_at' => null]);

        $this->post('/two-factor-challenge', ['code' => $otp])->assertRedirect('/login');
        $this->assertSame('guest', $this->me());
    }

    /** @return array<string, array{string}> */
    public static function secondSteps(): array
    {
        return ['code' => ['code'], 'recovery code' => ['recovery_code']];
    }

    #[DataProvider('secondSteps')]
    public function test_a_finished_challenge_leaves_neither_its_member_nor_its_generation(string $field): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);
        $this->assertSame(0, session(TwoFactorLoginRequest::GENERATION));

        $this->post('/two-factor-challenge', [$field => $field === 'code' ? $this->otp($member) : $member->recoveryCodes()[0]])->assertRedirect('/');

        $this->assertNoTotpChallengeLeft();
        $this->assertSame((string) $member->getKey(), $this->me());
    }

    public function test_a_mistyped_code_can_be_retried(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);

        $this->post('/two-factor-challenge', ['code' => '000000'])->assertRedirect('/two-factor-challenge');
        $this->post('/two-factor-challenge', ['code' => $this->otp($member)])->assertRedirect('/');

        $this->assertSame((string) $member->getKey(), $this->me());
    }

    public function test_a_challenge_begun_before_the_generation_existed_finishes(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);
        session()->forget(TwoFactorLoginRequest::GENERATION);

        $this->post('/two-factor-challenge', ['code' => $this->otp($member)])->assertRedirect('/');

        $this->assertSame((string) $member->getKey(), $this->me());
    }

    public function test_a_revocation_between_the_check_and_the_login_signs_the_device_out_on_its_next_request(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);
        Event::listen(ValidTwoFactorAuthenticationCodeProvided::class, fn () => $this->revoke($member));

        $this->post('/two-factor-challenge', ['code' => $this->otp($member)])->assertRedirect('/');

        $this->assertSame('guest', $this->me());
    }

    // The passkey challenge.

    public function test_a_ban_lifted_during_the_passkey_challenge_refuses_the_screen(): void
    {
        $member = $this->withPasskey($this->bannable());
        $this->startPasskeyChallenge($member);

        $this->banAndLift($member);

        $this->get('/login/passkey')->assertRedirect('/login');
        $this->assertNull(session(PasskeyChallenge::SLOT));
    }

    public function test_a_ban_lifted_during_the_passkey_challenge_refuses_the_proof(): void
    {
        $member = $this->withPasskey($this->bannable());
        $this->startPasskeyChallenge($member);
        $assertion = $this->challengeAssertion();

        $this->banAndLift($member);

        $this->postJson('/login/passkey', ['credential' => $assertion])->assertUnprocessable();
        $this->assertSame('guest', $this->me());
    }

    public function test_another_device_removing_another_passkey_ends_the_challenge(): void
    {
        $member = $this->withPasskey($this->withPasskey(Member::factory()->create()), FakeAuthenticator::forApp());
        $this->startPasskeyChallenge($member);
        $assertion = $this->challengeAssertion();
        $other = $this->sessionHolding($member, new Store('other-device', new ArraySessionHandler(120), Str::random(40)));

        $second = Passkey::where('credential_id', '!=', $this->authenticator->credentialId())->firstOrFail();
        app(GenerateNewRecoveryCodes::class)($member);
        app(DeleteMemberPasskey::class)($member->fresh(), (int) $second->getKey(), ReauthProof::password('password', true, false, null, $member->fresh()->recoveryCodes()[0]), $other);

        $this->postJson('/login/passkey', ['credential' => $assertion])->assertUnprocessable();
        $this->assertSame('guest', $this->me());
        $this->assertSame(1, Passkey::count());
    }

    public function test_a_passkey_challenge_begun_before_the_generation_existed_finishes(): void
    {
        $member = $this->withPasskey(Member::factory()->create());
        $this->startPasskeyChallenge($member);
        session()->forget(PasskeyChallenge::SLOT.'.generation');

        $this->postJson('/login/passkey', ['credential' => $this->challengeAssertion()])->assertOk();

        $this->assertSame((string) $member->getKey(), $this->me());
    }

    public function test_switching_from_the_totp_challenge_to_the_passkey_one_drops_the_generation_mark(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->startTotpChallenge($member);
        $this->assertTrue(session()->has(TwoFactorLoginRequest::GENERATION));

        Member::whereKey($member->getKey())->update(['two_factor_secret' => null, 'two_factor_confirmed_at' => null]);
        $this->withPasskey($member->fresh());
        $this->startPasskeyChallenge($member);

        $this->assertFalse(session()->has('login.id'));
        $this->assertFalse(session()->has(TwoFactorLoginRequest::GENERATION));
    }

    public function test_a_passkey_sign_in_at_the_login_screen_drops_the_totp_challenges_mark(): void
    {
        $member = $this->withPasskey($this->withTotp(Member::factory()->create()));
        $this->startTotpChallenge($member);
        $this->assertTrue(session()->has(TwoFactorLoginRequest::GENERATION));

        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        $this->postJson('/passkeys/login', ['credential' => $this->authenticator->assert($options)])->assertOk();

        $this->assertFalse(session()->has(TwoFactorLoginRequest::GENERATION));
    }

    // Each sign-in records the generation of the member it signed in.

    /** Raised first, so a sign-in that recorded nothing would compare the column's default and fail. */
    private function assertRecordsTheCurrentGeneration(Member $member, Closure $signIn): void
    {
        $this->revoke($member);
        $signIn();
        $this->assertSame((string) $member->getKey(), $this->me());

        $this->revoke($member);
        $this->assertSame('guest', $this->me());

        $signIn();
        $this->assertSame((string) $member->getKey(), $this->me());
    }

    public function test_the_password_login_records_it(): void
    {
        $member = Member::factory()->create();

        $this->assertRecordsTheCurrentGeneration($member, fn () => $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/'));
    }

    public function test_the_totp_challenge_records_it(): void
    {
        $member = $this->withTotp(Member::factory()->create());

        $this->assertRecordsTheCurrentGeneration($member, function () use ($member): void {
            $this->startTotpChallenge($member);
            $this->post('/two-factor-challenge', ['recovery_code' => $member->fresh()->recoveryCodes()[0]])->assertRedirect('/');
        });
    }

    public function test_the_passkey_challenge_records_it(): void
    {
        $member = $this->withPasskey(Member::factory()->create());

        $this->assertRecordsTheCurrentGeneration($member, function () use ($member): void {
            $this->startPasskeyChallenge($member);
            $this->postJson('/login/passkey', ['credential' => $this->challengeAssertion()])->assertOk();
        });
    }

    public function test_the_passkey_login_at_the_login_screen_records_it(): void
    {
        $member = $this->withPasskey(Member::factory()->create());

        $this->assertRecordsTheCurrentGeneration($member, function (): void {
            $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
            $this->postJson('/passkeys/login', ['credential' => $this->authenticator->assert($options)])->assertOk();
        });
    }

    public function test_a_completed_registration_signs_in_at_the_columns_default(): void
    {
        $raw = Str::random(40);
        RegistrationToken::create(['email' => 'newcomer@example.com', 'token' => hash('sha256', $raw), 'created_at' => now()]);

        $this->post("/register/{$raw}", ['name' => 'Newcomer', 'password' => 'sufficiently-long-pw', 'password_confirmation' => 'sufficiently-long-pw'])->assertRedirect('/');

        $member = Member::where('email', 'newcomer@example.com')->firstOrFail();
        $this->assertSame((string) $member->getKey(), $this->me());
        $this->revoke($member);
        $this->assertSame('guest', $this->me());
    }
}
