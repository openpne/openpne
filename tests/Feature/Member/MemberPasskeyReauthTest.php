<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\RegenerateMemberRecoveryCodes;
use App\Features\Member\ReauthPasskeyController;
use App\Http\Middleware\NoStore;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;

class MemberPasskeyReauthTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->captureSecurityLog();
    }

    private function registeredPasskey(Member $member): FakeAuthenticator
    {
        $authenticator = FakeAuthenticator::forApp();
        $options = app(GenerateRegistrationOptions::class)($member);
        $credential = WebAuthn::fromJson(json_encode($authenticator->attest(WebAuthn::toBrowserArray($options))), PublicKeyCredential::class);
        app(StorePasskey::class)($member, 'phone', $credential, $options);

        return $authenticator;
    }

    private function memberWithTwoFactor(): Member
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    /** @return array<string, mixed> */
    private function ceremonyOptions(string $purpose, ?string $subject = null): array
    {
        return $this->getJson('/member/reauth/passkey/options?'.http_build_query(['purpose' => $purpose, 'subject' => $subject]))->assertOk()->json('options');
    }

    private function prove(Member $member, ReauthPurpose $purpose, ?Member $target = null): void
    {
        $this->logInMember($member)->withSession([]);
        PasskeyProof::issue(app('session.store'), $member, $purpose, $target === null ? null : (string) $target->getKey());
    }

    public function test_the_ceremony_issues_a_proof_for_the_purpose_it_was_started_for(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        [$ai, $other] = Member::factory()->aiAccount($member)->count(2)->create();
        $this->logInMember($member);
        $subject = (string) $ai->getKey();

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($this->ceremonyOptions('ai-account-delete', $subject)), 'purpose' => 'passkey-remove', 'subject' => (string) $other->getKey()])
            ->assertOk()
            ->assertJsonPath('purpose', 'ai-account-delete');

        $this->assertTrue(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::AiAccountDelete, $subject));
        $this->assertFalse(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::AiAccountDelete, (string) $other->getKey()));
        $this->assertFalse(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::AiAccountDelete));
        $this->assertFalse(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::PasskeyRemove, $subject));
        $this->assertNotNull(Passkey::where('credential_id', $authenticator->credentialId())->value('last_used_at'));

        $logged = $this->assertOneSecurityEvent('passkey.verified');
        $this->assertSame('reauth', $logged['via']);
        $this->assertSame('ai-account-delete', $logged['purpose']);
    }

    public function test_a_challenge_verifies_once(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->logInMember($member);
        $options = $this->ceremonyOptions('mfa-recovery-codes');

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertOk();
        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])
            ->assertUnprocessable()->assertJsonValidationErrors('credential');
    }

    /** A parallel request that began earlier saves its stale session over the pulled slot. */
    public function test_a_challenge_verifies_once_even_when_the_session_is_rewound(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->logInMember($member);
        $options = $this->ceremonyOptions('mfa-recovery-codes');
        $slot = session(ReauthPasskeyController::OPTIONS_SLOT);

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertOk();

        $this->withSession([ReauthPasskeyController::OPTIONS_SLOT => $slot, PasskeyProof::SLOT => null]);
        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])
            ->assertUnprocessable()->assertJsonValidationErrors('credential');
        $this->assertFalse(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::MfaRecoveryCodes));
    }

    public function test_another_members_passkey_is_refused(): void
    {
        $member = Member::factory()->create();
        $this->registeredPasskey($member);
        $theirs = $this->registeredPasskey(Member::factory()->create());
        $this->logInMember($member);

        $this->postJson('/member/reauth/passkey', ['credential' => $theirs->assert($this->ceremonyOptions('mfa-recovery-codes'))])
            ->assertUnprocessable();

        $this->assertFalse(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::MfaRecoveryCodes));
        $failed = $this->assertOneSecurityEvent('passkey.failed');
        $this->assertSame('reauth', $failed['via']);
    }

    public function test_an_assertion_without_user_verification_is_refused(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $authenticator->userVerified = false;
        $this->logInMember($member);
        $this->withSession(['locale' => 'ja']);

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($this->ceremonyOptions('mfa-recovery-codes'))])
            ->assertUnprocessable()
            ->assertJsonPath('errors.credential.0', __('Unable to verify passkey. Please try again.', [], 'ja'));

        $this->assertFalse(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::MfaRecoveryCodes));
    }

    public function test_the_login_challenge_is_a_different_slot(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);

        // A challenge minted for the login screen, as a guest, then carried into the signed-in session.
        $login = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        $this->logInMember($member);

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($login)])
            ->assertUnprocessable()->assertJsonValidationErrors('credential');

        $this->ceremonyOptions('mfa-recovery-codes');
        $this->assertNotNull(session('passkey.verification_options'));
        $this->assertNotNull(session(ReauthPasskeyController::OPTIONS_SLOT));
    }

    public function test_options_are_refused_for_an_unknown_purpose_or_a_member_without_a_passkey(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);

        $this->getJson('/member/reauth/passkey/options?purpose=ai-account-delete')->assertNotFound();

        $this->registeredPasskey($member);
        $this->getJson('/member/reauth/passkey/options?purpose=nonsense')->assertNotFound();
        $this->getJson('/member/reauth/passkey/options')->assertNotFound();
    }

    public function test_a_proof_stands_in_for_the_password(): void
    {
        $member = Member::factory()->create();
        $ai = Member::factory()->aiAccount($member)->create();
        $this->prove($member, ReauthPurpose::AiAccountDelete, $ai);

        $this->post(route('member.config.ai.destroy', $ai))->assertSessionHasNoErrors()->assertRedirect();

        $this->assertModelMissing($ai);
        $this->assertNull(session(PasskeyProof::SLOT));
    }

    /** A JSON form may post the password field empty when a proof was given instead. */
    public function test_an_empty_password_in_a_json_body_is_no_password(): void
    {
        $member = Member::factory()->create();
        [$first, $second] = Member::factory()->aiAccount($member)->count(2)->create();
        $this->prove($member, ReauthPurpose::AiAccountDelete, $first);

        $this->postJson(route('member.config.ai.destroy', $first), ['current_password' => ''])->assertRedirect();
        $this->assertNull(session(PasskeyProof::SLOT));

        $this->postJson(route('member.config.ai.destroy', $second), ['current_password' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['current_password' => __('validation.required', ['attribute' => __('validation.attributes.current_password')])]);
    }

    public function test_a_proof_for_another_purpose_or_an_old_one_is_refused(): void
    {
        $member = Member::factory()->create();
        [$ai, $other] = Member::factory()->aiAccount($member)->count(2)->create();

        $this->prove($member, ReauthPurpose::PasskeyRemove, $ai);
        $this->post(route('member.config.ai.destroy', $ai))->assertSessionHasErrors('current_password');

        $this->prove($member, ReauthPurpose::AiAccountDelete, $other);
        $this->post(route('member.config.ai.destroy', $ai))->assertSessionHasErrors('current_password');

        $this->prove($member, ReauthPurpose::AiAccountDelete);
        $this->post(route('member.config.ai.destroy', $ai))->assertSessionHasErrors('current_password');

        $this->prove($member, ReauthPurpose::AiAccountDelete, $ai);
        $this->travel(121)->seconds();
        $this->post(route('member.config.ai.destroy', $ai))->assertSessionHasErrors('current_password');

        $this->assertModelExists($ai);
    }

    public function test_a_proof_made_for_another_member_is_refused(): void
    {
        $member = Member::factory()->create();
        $ai = Member::factory()->aiAccount($member)->create();
        $other = Member::factory()->create();
        $this->prove($other, ReauthPurpose::AiAccountDelete, $ai);
        $this->logInMember($member);

        $this->post(route('member.config.ai.destroy', $ai))->assertSessionHasErrors('current_password');
        $this->assertModelExists($ai);
    }

    /** A second request read the same session payload: replaying the slot stands in for the parallel read. */
    public function test_a_proof_is_spent_by_the_first_request_even_when_the_session_is_rewound(): void
    {
        $member = Member::factory()->create();
        $this->registeredPasskey($member);
        $this->prove($member, ReauthPurpose::MfaRecoveryCodes);
        $issued = session(PasskeyProof::SLOT);

        $this->post('/member/config/mfa/recovery-codes')->assertSessionHasNoErrors();
        $codes = $member->fresh()->two_factor_recovery_codes;

        $this->withSession([PasskeyProof::SLOT => $issued]);
        $this->post('/member/config/mfa/recovery-codes')->assertSessionHasErrors('current_password');
        $this->assertSame($codes, $member->fresh()->two_factor_recovery_codes);
    }

    /** The database store drops an entry in the very second it expires, which is the last second the proof's age allows. */
    public function test_a_spent_proof_stays_spent_through_its_last_second(): void
    {
        config(['cache.default' => 'database']);
        $this->freezeSecond();
        $member = Member::factory()->create();
        $this->registeredPasskey($member);
        $this->prove($member, ReauthPurpose::MfaRecoveryCodes);
        $issued = session(PasskeyProof::SLOT);

        $this->post('/member/config/mfa/recovery-codes')->assertSessionHasNoErrors();

        $this->travel(120)->seconds();
        $this->withSession([PasskeyProof::SLOT => $issued]);
        $this->post('/member/config/mfa/recovery-codes')->assertSessionHasErrors('current_password');
    }

    public function test_a_used_challenge_stays_used_through_its_last_second(): void
    {
        config(['cache.default' => 'database']);
        $this->freezeSecond();
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->logInMember($member);
        $options = $this->ceremonyOptions('mfa-recovery-codes');
        $slot = session(ReauthPasskeyController::OPTIONS_SLOT);

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertOk();

        $this->travel(ReauthPasskeyController::CEREMONY_SECONDS)->seconds();
        $this->withSession([ReauthPasskeyController::OPTIONS_SLOT => $slot]);
        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertUnprocessable();
    }

    public function test_a_password_that_was_sent_is_verified_and_leaves_the_proof_alone(): void
    {
        $member = Member::factory()->create();
        $ai = Member::factory()->aiAccount($member)->create();
        $this->prove($member, ReauthPurpose::AiAccountDelete, $ai);

        $this->post(route('member.config.ai.destroy', $ai), ['current_password' => 'wrong-password'])->assertSessionHasErrors('current_password');
        $this->assertModelExists($ai);
        $this->post(route('member.config.ai.destroy', $ai), ['current_password' => 'password'])->assertSessionHasNoErrors();

        $this->assertTrue(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::AiAccountDelete, (string) $ai->getKey()));
    }

    public function test_a_passkey_check_for_an_authenticator_app_set_up_answers_it(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->logInMember($member);

        $reply = $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($this->ceremonyOptions('mfa-setup', '0'))])
            ->assertCreated()
            ->assertHeader('Cache-Control', NoStore::HEADER);

        $this->assertSame(decrypt($member->fresh()->two_factor_secret), $reply->json('secret'));
        $this->assertSame(1, $reply->json('version'));
    }

    public function test_a_passkey_check_from_a_stale_set_up_page_rotates_nothing(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->logInMember($member);
        $options = $this->ceremonyOptions('mfa-setup', '0');
        $member->forceFill(['mfa_setup_version' => 1])->save();

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])
            ->assertStatus(409)
            ->assertExactJson(['reason' => 'stale']);

        $this->assertNull($member->fresh()->two_factor_secret);
        $this->assertDatabaseCount('reauth_grants', 0);
    }

    public function test_a_passkey_check_for_adding_one_answers_the_registration(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->logInMember($member);

        $reply = $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($this->ceremonyOptions('passkey-add'))])
            ->assertCreated();

        $this->assertNotNull($reply->json('options.challenge'));
        $this->assertNotNull(session('passkey.registration_options'));
    }

    public function test_a_proof_removes_a_live_factor_without_a_code(): void
    {
        $member = $this->memberWithTwoFactor();
        $this->prove($member, ReauthPurpose::MfaDisable);

        $this->post('/member/config/mfa/disable')->assertSessionHasNoErrors();

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_new_recovery_codes_still_take_a_totp_code_beside_the_proof(): void
    {
        $member = $this->memberWithTwoFactor();
        $before = $member->two_factor_recovery_codes;

        $this->prove($member, ReauthPurpose::MfaRecoveryCodes);
        $this->post('/member/config/mfa/recovery-codes')->assertSessionHasErrors('code');
        $this->assertTrue(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::MfaRecoveryCodes));

        $this->post('/member/config/mfa/recovery-codes', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertSame($before, $member->fresh()->two_factor_recovery_codes);

        $this->prove($member, ReauthPurpose::MfaRecoveryCodes);
        $this->post('/member/config/mfa/recovery-codes', ['code' => app(Google2FA::class)->getCurrentOtp(decrypt($member->two_factor_secret))])
            ->assertSessionHasNoErrors();
        $this->assertNotSame($before, $member->fresh()->two_factor_recovery_codes);
    }

    /** The request saw no factor and asked for no code; one confirmed since must not get codes without it. */
    public function test_new_recovery_codes_fail_closed_when_a_factor_went_live_after_the_passkey_request_was_validated(): void
    {
        $member = $this->memberWithTwoFactor();
        $before = $member->two_factor_recovery_codes;

        $session = $this->sessionHolding($member);
        PasskeyProof::issue($session, $member, ReauthPurpose::MfaRecoveryCodes);

        try {
            app(RegenerateMemberRecoveryCodes::class)($member, ReauthProof::passkey(false, null, ReauthPurpose::MfaRecoveryCodes), $session);
            $this->fail('The proof was meant to be refused.');
        } catch (ValidationException $e) {
            $this->assertSame([__('Your two-factor settings changed while this page was open. Please try again.')], $e->errors()['current_password']);
        }

        $this->assertSame($before, $member->fresh()->two_factor_recovery_codes);
    }

    public function test_the_ceremony_routes_are_throttled_per_member(): void
    {
        $member = Member::factory()->create();
        $this->registeredPasskey($member);
        $this->logInMember($member);

        // The challenge GET is exempt, since a cancelled browser prompt refetches it.
        for ($i = 0; $i < 12; $i++) {
            $this->ceremonyOptions('mfa-recovery-codes');
        }

        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/member/reauth/passkey', [])->assertUnprocessable();
        }

        $this->postJson('/member/reauth/passkey', [])->assertTooManyRequests();
    }

    public function test_an_operation_ceremony_begun_under_a_login_since_replaced_proves_nothing(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->logInMember($member);
        $options = $this->ceremonyOptions('mfa-recovery-codes');
        $this->logInMember($member);

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertUnprocessable();

        $this->assertNull(session(PasskeyProof::SLOT));
        $this->assertNull(Passkey::where('credential_id', $authenticator->credentialId())->value('last_used_at'));
    }

    /** @return array<string, array{string}> */
    public static function proofPurposes(): array
    {
        return ['run on the check' => ['mfa-recovery-codes'], 'sent with the operation' => ['admin-entry']];
    }

    #[DataProvider('proofPurposes')]
    public function test_an_operation_ceremony_from_a_login_without_an_identifier_signs_in_again_before_verifying(string $purpose): void
    {
        $member = Member::factory()->administrator()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->actingAs($member, 'member');

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($this->ceremonyOptions($purpose))])
            ->assertUnauthorized()->assertJsonPath('reason', 'relogin');

        $this->assertGuest('member');
        $this->assertNull(Passkey::where('credential_id', $authenticator->credentialId())->value('last_used_at'));
    }

    public function test_a_target_gone_after_the_options_is_answered_before_the_assertion_is_verified(): void
    {
        $member = Member::factory()->create();
        $authenticator = $this->registeredPasskey($member);
        $this->registeredPasskey($member);
        $other = $member->passkeys()->latest('id')->firstOrFail();
        $this->logInMember($member);
        $options = $this->ceremonyOptions('passkey-remove', (string) $other->getKey());
        $other->delete();

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertNotFound();

        $this->assertNull(session(PasskeyProof::SLOT));
        $this->assertNull(Passkey::where('credential_id', $authenticator->credentialId())->value('last_used_at'));
        $this->assertSame([], $this->securityRecords('passkey.verified'));
        $this->assertSame([], $this->securityRecords('passkey.failed'));
    }
}
