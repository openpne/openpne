<?php

namespace Tests\Feature\Member;

use App\Auth\AdminEntry;
use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\VerifyReauthProof;
use App\Features\Member\Actions\EnableMemberMfa;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use PHPUnit\Framework\Attributes\TestWith;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\ActsAsAdmin;
use Tests\Concerns\RecordsViteEntries;
use Tests\TestCase;

class MemberStepUpSecondFactorTest extends TestCase
{
    use ActsAsAdmin;
    use RecordsViteEntries;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function passkeyHolder(?Member $member = null): Member
    {
        $member ??= Member::factory()->create();
        $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        app(GenerateNewRecoveryCodes::class)($member);

        return $member->fresh();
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

    public function test_a_passkey_holder_starting_totp_proves_a_second_factor_beside_the_password(): void
    {
        $member = $this->passkeyHolder();
        $codes = $member->recoveryCodes();

        $this->logInMember($member)
            ->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])
            ->assertJsonValidationErrors('recovery_code');
        $this->assertNull($member->fresh()->two_factor_secret);

        $this->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'recovery_code' => $codes[0], 'subject' => '0'])
            ->assertCreated();
        $this->assertNotNull($member->fresh()->two_factor_secret);
        $this->assertNotContains($codes[0], $member->fresh()->recoveryCodes());
    }

    public function test_a_totp_holder_starting_totp_is_asked_for_the_code_before_being_refused(): void
    {
        $member = $this->withTotp(Member::factory()->create());

        $this->logInMember($member)
            ->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])
            ->assertJsonValidationErrors('code');
    }

    /** The request rules refuse this before the verifier, so the verifier is called directly. */
    public function test_the_verifier_never_takes_a_pending_totp_code_for_the_second_factor(): void
    {
        $member = $this->passkeyHolder();
        $codes = $member->recoveryCodes();
        app(EnableMemberMfa::class)($member);

        try {
            app(VerifyReauthProof::class)($member->fresh(), ReauthProof::password('password', true, false, $this->otp($member), null), $this->sessionHolding($member->fresh()));
            $this->fail('A pending code proved the step-up.');
        } catch (ValidationException $e) {
            $this->assertSame(['recovery_code'], array_keys($e->errors()));
        }
        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    public function test_cancelling_a_pending_set_up_asks_a_passkey_holder_for_nothing(): void
    {
        $member = $this->passkeyHolder();
        app(EnableMemberMfa::class)($member);

        $this->logInMember($member)->post('/member/config/mfa/disable', ['version' => (string) $member->fresh()->mfa_setup_version])->assertSessionHasNoErrors();

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_a_passkey_gained_after_the_rules_ran_fails_the_password_alone_closed(): void
    {
        $member = $this->createAdmin();
        $this->app->bind(VerifyReauthProof::class, function () use ($member) {
            $member->passkeys()->create(['name' => 'other tab', 'credential_id' => Str::random(20), 'credential' => []]);

            return new VerifyReauthProof;
        });

        $this->logInMember($member)
            ->post(route('member.admin_entry.store'), ['current_password' => 'password'])
            ->assertSessionHasErrors('current_password');
        $this->assertNull(session(AdminEntry::SESSION_KEY));
    }

    public function test_totp_removed_beside_a_passkey_after_the_rules_ran_fails_closed(): void
    {
        $member = $this->withTotp($this->passkeyHolder($this->createAdmin()));
        $code = $this->otp($member);
        $this->app->bind(VerifyReauthProof::class, function () use ($member) {
            $member->fresh()->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

            return new VerifyReauthProof;
        });

        $this->logInMember($member)
            ->post(route('member.admin_entry.store'), ['current_password' => 'password', 'code' => $code])
            ->assertSessionHasErrors('current_password');
        $this->assertNull(session(AdminEntry::SESSION_KEY));
    }

    #[TestWith(['passkey-add', false])]
    #[TestWith(['mfa-setup', true])]
    public function test_a_classic_identity_check_loads_the_script_that_posts_it_once(string $purpose, bool $holdsPasskey): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $vite = $this->recordViteEntries();

        $this->logInMember($holdsPasskey ? $this->passkeyHolder() : Member::factory()->create())
            ->get(route('member.reauth.show', ['purpose' => $purpose, 'method' => $holdsPasskey ? 'recovery' : 'password', 'subject' => '0']))->assertOk()
            ->assertSee('<tr data-reauth-once>', false);

        $this->assertContains('resources/js/reauth-submit-once-classic.ts', $vite->entries);
    }
}
