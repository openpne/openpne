<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\PasskeyRegistrationBinding;
use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Features\AiAccount\Actions\DeleteAiAccount;
use App\Features\AiAccount\Actions\IssueMcpToken;
use App\Features\Member\Actions\ChangeMemberPassword;
use App\Features\Member\Actions\ConfirmMemberMfa;
use App\Features\Member\Actions\DeleteMemberPasskey;
use App\Features\Member\Actions\DisableMemberMfa;
use App\Features\Member\Actions\RegenerateMemberRecoveryCodes;
use App\Features\Member\Actions\RegisterMemberPasskey;
use App\Features\Member\Actions\RequestEmailChange;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

class SessionCredentialTest extends TestCase
{
    use RefreshDatabase;

    private function store(): Session
    {
        return $this->app['session.store'];
    }

    private function generationKey(): string
    {
        return Auth::guard('member')->generationKey();
    }

    private function passwordless(Member $member): Member
    {
        DB::table('members')->where('id', $member->getKey())->update(['password' => null]);

        return $member->fresh();
    }

    public function test_a_session_holds_the_row_it_signed_in_as(): void
    {
        $member = Member::factory()->create();

        $this->assertTrue(SessionCredential::stillHolds($this->sessionHolding($member), $member->fresh()));
    }

    public function test_a_stale_generation_is_refused_though_the_hash_matches(): void
    {
        $member = Member::factory()->create();
        $session = $this->sessionHolding($member);
        Member::whereKey($member->getKey())->increment('session_generation');

        $this->assertFalse(SessionCredential::stillHolds($session, $member->fresh()));
    }

    public function test_a_banned_row_is_refused(): void
    {
        $member = Member::factory()->create();
        $session = $this->sessionHolding($member);
        Member::whereKey($member->getKey())->update(['is_login_rejected' => true]);

        $this->assertFalse(SessionCredential::stillHolds($session, $member->fresh()));
    }

    public function test_the_hash_is_taken_in_both_forms_auth_session_takes(): void
    {
        $member = Member::factory()->create();
        $session = $this->sessionHolding($member);

        $session->put('password_hash_member', (string) $member->password);
        $this->assertTrue(SessionCredential::stillHolds($session, $member->fresh()));

        $session->put('password_hash_member', Auth::guard('member')->hashPasswordForCookie(bcrypt('an-older-password')));
        $this->assertFalse(SessionCredential::stillHolds($session, $member->fresh()));
    }

    public function test_a_session_without_a_hash_holds_only_a_row_without_a_password(): void
    {
        $member = $this->passwordless(Member::factory()->create());
        $this->assertFalse($this->store()->has('password_hash_member'));

        $this->assertTrue(SessionCredential::stillHolds($this->store(), $member));

        DB::table('members')->where('id', $member->getKey())->update(['password' => '']);
        $this->assertTrue(SessionCredential::stillHolds($this->store(), $member->fresh()));

        DB::table('members')->where('id', $member->getKey())->update(['password' => bcrypt('set-elsewhere')]);
        $this->assertFalse(SessionCredential::stillHolds($this->store(), $member->fresh()));
    }

    /**
     * The same call is made twice with a correct proof: refused while the session's generation is behind
     * the row's, accepted once it is not, so the refusal cannot come from a faulty proof.
     *
     * @param  Closure(Session): mixed  $act
     * @param  Closure(): mixed  $state
     */
    private function assertOnlyACurrentSessionGetsThrough(Member $member, Closure $act, Closure $state): void
    {
        $session = $this->sessionHolding($member);
        $before = $state();
        Member::whereKey($member->getKey())->increment('session_generation');

        try {
            $act($session);
            $this->fail('A session behind the member was meant to be refused.');
        } catch (AuthenticationException) {
        }
        $this->assertEquals($before, $state());

        $act($this->sessionHolding($member));
        $this->assertNotEquals($before, $state());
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

    /** @return array{PublicKeyCredential, PublicKeyCredentialCreationOptions} */
    private function attestation(Member $member): array
    {
        $options = app(GenerateRegistrationOptions::class)($member);
        $credential = WebAuthn::fromJson(json_encode(FakeAuthenticator::forApp()->attest(WebAuthn::toBrowserArray($options))), PublicKeyCredential::class);

        return [$credential, $options];
    }

    private function withPasskey(Member $member): Member
    {
        [$credential, $options] = $this->attestation($member);
        app(StorePasskey::class)($member, 'phone', $credential, $options);

        return $member->fresh();
    }

    public function test_registering_a_further_passkey(): void
    {
        $member = $this->withPasskey(Member::factory()->create());
        [$credential, $options] = $this->attestation($member);

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(RegisterMemberPasskey::class)($member->fresh(), $credential, $options, $session, $this->grantFor($member, ReauthPurpose::PasskeyAdd, $session, PasskeyRegistrationBinding::subject($options))),
            fn () => Passkey::count(),
        );
    }

    public function test_regenerating_recovery_codes(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $otp = $this->otp($member);

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(RegenerateMemberRecoveryCodes::class)($member->fresh(), ReauthProof::password('password', true, true, $otp, null), $session),
            fn () => $member->fresh()->two_factor_recovery_codes,
        );
    }

    public function test_requesting_an_email_change(): void
    {
        Notification::fake();
        $member = Member::factory()->create();

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(RequestEmailChange::class)($member->fresh(), 'new@example.com', $session, $this->grantFor($member, ReauthPurpose::EmailChange, $session)),
            fn () => EmailChangeRequest::count(),
        );
    }

    public function test_issuing_an_mcp_token_for_an_owned_ai_account(): void
    {
        $member = Member::factory()->create();
        $ai = Member::factory()->aiAccount($member)->create();

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(IssueMcpToken::class)($ai, false, $session, $this->grantFor($member, ReauthPurpose::AiToken, $session, (string) $ai->getKey())),
            fn () => $ai->tokens()->count(),
        );
    }

    public function test_confirming_an_authenticator_app(): void
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $otp = $this->otp($member);

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(ConfirmMemberMfa::class)($member->fresh(), $otp, $session, $this->grantFor($member, ReauthPurpose::MfaSetup, $session, decrypt($member->fresh()->two_factor_secret))),
            fn () => $member->fresh()->two_factor_confirmed_at,
        );
    }

    public function test_removing_an_authenticator_app(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $otp = $this->otp($member);

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(DisableMemberMfa::class)($member->fresh(), ReauthProof::password('password', true, true, $otp, null), $session),
            fn () => $member->fresh()->two_factor_secret,
        );
    }

    public function test_removing_a_passkey(): void
    {
        $member = $this->withPasskey(Member::factory()->create());
        $passkeyId = (int) Passkey::firstOrFail()->getKey();
        app(GenerateNewRecoveryCodes::class)($member);
        $code = $member->fresh()->recoveryCodes()[0];

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(DeleteMemberPasskey::class)($member->fresh(), $passkeyId, ReauthProof::password('password', true, false, null, $code), $session),
            fn () => Passkey::count(),
        );
    }

    public function test_deleting_an_ai_account(): void
    {
        $member = Member::factory()->create();
        $ai = Member::factory()->aiAccount($member)->create();

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(DeleteAiAccount::class)($member->fresh(), $ai, ReauthProof::password('password', false, false, null, null), $session),
            fn () => Member::whereKey($ai->getKey())->exists(),
        );
    }

    public function test_changing_the_password_while_signed_in(): void
    {
        $member = Member::factory()->create();

        $this->assertOnlyACurrentSessionGetsThrough(
            $member,
            fn (Session $session) => app(ChangeMemberPassword::class)($member->fresh(), 'new-secret-pass', $session, $this->grantFor($member, ReauthPurpose::PasswordChange, $session)),
            fn () => $member->fresh()->password,
        );
    }

    public function test_a_passwordless_member_registers_and_regenerates_until_the_row_gains_a_password(): void
    {
        $member = $this->passwordless($this->withPasskey(Member::factory()->create()));
        [$credential, $options] = $this->attestation($member);

        app(RegisterMemberPasskey::class)($member, $credential, $options, $this->store(), $this->grantFor($member, ReauthPurpose::PasskeyAdd, null, PasskeyRegistrationBinding::subject($options)));
        PasskeyProof::issue($this->store(), $member->fresh(), ReauthPurpose::MfaRecoveryCodes);
        $codes = app(RegenerateMemberRecoveryCodes::class)($member->fresh(), ReauthProof::passkey(false, null, ReauthPurpose::MfaRecoveryCodes), $this->store());
        app(RequestEmailChange::class)($member->fresh(), 'new@example.com', $this->store(), $this->grantFor($member, ReauthPurpose::EmailChange));
        $this->assertSame(2, Passkey::count());
        $this->assertIsString($codes);
        $this->assertSame(1, EmailChangeRequest::where('member_id', $member->getKey())->count());

        DB::table('members')->where('id', $member->getKey())->update(['password' => bcrypt('set-elsewhere')]);
        [$another, $anotherOptions] = $this->attestation($member->fresh());
        $this->expectException(AuthenticationException::class);
        app(RegisterMemberPasskey::class)($member->fresh(), $another, $anotherOptions, $this->store(), $this->grantFor($member->fresh(), ReauthPurpose::PasskeyAdd, null, PasskeyRegistrationBinding::subject($anotherOptions)));
    }
}
