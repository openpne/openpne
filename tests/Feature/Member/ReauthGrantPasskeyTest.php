<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\ReauthPasskeyController;
use App\Models\Member;
use App\Models\ReauthGrant;
use App\Models\Vendor\Passkey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;

class ReauthGrantPasskeyTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    private FakeAuthenticator $authenticator;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->member = Member::factory()->create();
        $this->authenticator = FakeAuthenticator::forApp();
        $options = app(GenerateRegistrationOptions::class)($this->member);
        $credential = WebAuthn::fromJson(json_encode($this->authenticator->attest(WebAuthn::toBrowserArray($options))), PublicKeyCredential::class);
        app(StorePasskey::class)($this->member, 'phone', $credential, $options);
    }

    /** @return array<string, mixed> */
    private function ceremonyOptions(string $purpose): array
    {
        return $this->getJson('/member/reauth/passkey/options?purpose='.$purpose)->assertOk()->json('options');
    }

    /** @param  array<string, mixed>  $options */
    private function verify(array $options): TestResponse
    {
        return $this->postJson('/member/reauth/passkey', ['credential' => $this->authenticator->assert($options)]);
    }

    public function test_a_passkey_check_issues_a_grant_the_save_spends(): void
    {
        $this->freezeSecond();
        $this->logInMember($this->member);
        $options = $this->ceremonyOptions('email-change');
        $this->assertNull(session(ReauthPasskeyController::OPTIONS_SLOT));
        $this->assertSame(ReauthPasskeyController::SLOT_SHAPE, session(ReauthPasskeyController::GRANT_SLOT.'.v'));
        $id = str_repeat('a', 40);
        $login = ReauthLogin::identifier(session()->driver());

        $response = $this->withCookie((string) config('session.cookie'), $id)->verify($options)->assertCreated();

        $grant = (string) $response->json('grant');
        $this->assertSame(ReauthPurpose::EmailChange->grantSeconds(), $response->json('expiresIn'));
        $this->assertNotSame($id, session()->getId());
        $this->assertSame($login, ReauthLogin::identifier(session()->driver()));
        $this->assertNull(session(PasskeyProof::SLOT));
        $this->post('/member/config/email', ['reauth_grant' => $grant, 'new_email' => 'new@example.com'])
            ->assertRedirect(route('member.config', ['category' => 'email']));
    }

    public function test_options_are_refused_for_what_the_purpose_does_not_admit(): void
    {
        $theirs = Member::factory()->aiAccount(Member::factory()->create())->create();
        $mine = Member::factory()->aiAccount($this->member)->create();
        $this->logInMember($this->member);

        $this->getJson('/member/reauth/passkey/options?purpose=ai-token&subject='.$theirs->getKey())->assertNotFound();
        $this->getJson('/member/reauth/passkey/options?purpose=ai-token')->assertNotFound();
        $this->getJson('/member/reauth/passkey/options?purpose=email-change&subject='.$mine->getKey())->assertNotFound();
        $this->getJson('/member/reauth/passkey/options?purpose=ai-token&subject='.$mine->getKey())->assertOk();
        $this->assertSame((string) $mine->getKey(), session(ReauthPasskeyController::GRANT_SLOT)['subject']);

        $this->member->forceFill(['admin_granted_at' => now(), 'admin_generation' => 1])->save();
        $this->getJson('/member/reauth/passkey/options?purpose=withdrawal')->assertNotFound();
    }

    public function test_options_from_the_proof_slot_never_issue_a_grant_for_a_purpose_on_grants(): void
    {
        $this->logInMember($this->member);
        $options = $this->ceremonyOptions('mfa-recovery-codes');
        $this->withSession([ReauthPasskeyController::OPTIONS_SLOT => ['purpose' => 'email-change'] + session(ReauthPasskeyController::OPTIONS_SLOT)]);

        $this->verify($options)->assertUnprocessable();

        $this->assertSame(0, ReauthGrant::count());
        $this->assertFalse(PasskeyProof::stands(app('session.store'), $this->member, ReauthPurpose::EmailChange));
    }

    public function test_a_grant_slot_of_another_shape_is_refused(): void
    {
        $this->logInMember($this->member);
        $options = $this->ceremonyOptions('email-change');
        $this->withSession([ReauthPasskeyController::GRANT_SLOT => ['v' => ReauthPasskeyController::SLOT_SHAPE + 1] + session(ReauthPasskeyController::GRANT_SLOT)]);

        $this->verify($options)->assertUnprocessable();
        $this->assertSame(0, ReauthGrant::count());
    }

    public function test_an_operation_slot_from_before_its_shape_proves_nothing(): void
    {
        $this->logInMember($this->member);
        $options = $this->ceremonyOptions('mfa-recovery-codes');
        $this->withSession([ReauthPasskeyController::OPTIONS_SLOT => array_diff_key(session(ReauthPasskeyController::OPTIONS_SLOT), array_flip(['v', 'member', 'login', 'subject']))]);

        $this->verify($options)->assertUnprocessable();
        $this->assertNull(session(PasskeyProof::SLOT));
    }

    public function test_the_slot_answered_is_the_one_whose_challenge_was_signed(): void
    {
        $this->logInMember($this->member);
        $proofOptions = $this->ceremonyOptions('mfa-recovery-codes');
        $proofSlot = session(ReauthPasskeyController::OPTIONS_SLOT);
        $this->ceremonyOptions('email-change');
        // A request that began before the second options wrote the first slot back.
        $this->withSession([ReauthPasskeyController::OPTIONS_SLOT => $proofSlot]);

        $this->verify($proofOptions)->assertOk()->assertJsonPath('purpose', 'mfa-recovery-codes');

        $this->assertSame(0, ReauthGrant::count());
        $this->assertNull(session(ReauthPasskeyController::GRANT_SLOT));
    }

    public function test_a_session_from_before_login_identifiers_signs_in_again_before_the_assertion_is_verified(): void
    {
        $this->actingAs($this->member, 'member');
        $options = $this->ceremonyOptions('email-change');

        $this->verify($options)->assertUnauthorized()->assertJsonPath('reason', 'relogin')
            ->assertSessionHas('status', __('Please sign in again to continue.'));

        $this->assertGuest('member');
        $this->assertSame(0, ReauthGrant::count());
        $this->assertNull(Passkey::where('credential_id', $this->authenticator->credentialId())->value('last_used_at'));
    }

    public function test_a_ceremony_begun_under_a_login_since_replaced_issues_nothing(): void
    {
        $this->logInMember($this->member);
        $options = $this->ceremonyOptions('email-change');
        $this->logInMember($this->member);

        $this->verify($options)->assertUnprocessable();

        $this->assertSame(0, ReauthGrant::count());
        $this->assertNull(Passkey::where('credential_id', $this->authenticator->credentialId())->value('last_used_at'));
        $this->verify($this->ceremonyOptions('email-change'))->assertCreated();
    }

    public function test_one_assertion_issues_one_grant(): void
    {
        $this->logInMember($this->member);
        $options = $this->ceremonyOptions('email-change');
        $slot = session(ReauthPasskeyController::GRANT_SLOT);

        $this->verify($options)->assertCreated();
        $this->withSession([ReauthPasskeyController::GRANT_SLOT => $slot]);
        $this->verify($options)->assertUnprocessable();

        $this->assertSame(1, ReauthGrant::count());
    }
}
