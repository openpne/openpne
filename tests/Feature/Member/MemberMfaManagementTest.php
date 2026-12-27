<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class MemberMfaManagementTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private function memberWithPendingSetup(): Member
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);

        return $member->fresh();
    }

    private function memberWithTwoFactor(): Member
    {
        $member = $this->memberWithPendingSetup();
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function currentOtp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->two_factor_secret));
    }

    /** As the check leaves it, bound to the pending secret the member holds now. */
    private function setupGrant(Member $member): string
    {
        return $this->grantFor($member, ReauthPurpose::MfaSetup, subject: decrypt($member->fresh()->two_factor_secret));
    }

    private function insertOtherDeviceSession(Member $member): void
    {
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            'id' => 'other-device-session', 'user_id' => $member->getKey(),
            'payload' => base64_encode('{}'), 'last_activity' => now()->getTimestamp(),
        ]);
    }

    public function test_a_wrong_password_is_rejected_on_every_management_post(): void
    {
        // Whenever the field is provided it must be the account password, whether the factor is live or not.
        $member = Member::factory()->create();

        foreach (['disable', 'recovery-codes'] as $action) {
            $this->logInMember($member)
                ->post("/member/config/mfa/{$action}", ['current_password' => 'wrong-password', 'code' => '000000'])
                ->assertSessionHasErrors('current_password');
        }

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_classic_shows_the_password_error_on_the_check_that_was_submitted(): void
    {
        // No assertSessionHasErrors between the POST and the GET: reading the session ages the flash
        // and would blank the render under test.
        $member = $this->memberWithTwoFactor();

        foreach (['mfa-disable' => '/member/config/mfa/disable', 'mfa-recovery-codes' => '/member/config/mfa/recovery-codes'] as $purpose => $operation) {
            $this->logInMember($member)
                ->from("/member/reauth/{$purpose}")
                ->post($operation, ['current_password' => 'wrong-password'])
                ->assertRedirect("/member/reauth/{$purpose}");
            $this->get("/member/reauth/{$purpose}")
                ->assertSeeInOrder(['id="reauth_password"', 'The password is incorrect.'], false);
        }
    }

    public function test_disabling_a_live_factor_lands_on_the_modern_settings_hub(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = $this->memberWithTwoFactor();

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertRedirect('/member/config')
            ->assertSessionHas('status');
    }

    public function test_disabling_a_live_factor_without_the_password_is_rejected(): void
    {
        $member = $this->memberWithTwoFactor();

        // With neither a password nor a second-factor proof, both required errors flash together
        // (the FormRequest collects them; the controller's value checks never run), so the page
        // shows what is missing rather than just the first field.
        $this->logInMember($member)
            ->post('/member/config/mfa/disable')
            ->assertSessionHasErrors(['current_password', 'code']);

        $this->assertNotNull($member->fresh()->two_factor_secret);
    }

    public function test_the_classic_category_renders_each_state(): void
    {
        $member = Member::factory()->create();

        $this->logInMember($member)->get('/member/config?category=mfa')
            ->assertOk()
            ->assertSee('id="member_config_mfa"', false)
            ->assertSee(route('member.reauth.show', ['purpose' => 'mfa-setup']), false);

        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $this->logInMember($member->fresh())->get('/member/config?category=mfa')
            ->assertOk()
            ->assertSee(__('Start the set-up again'))
            ->assertDontSee('data:image/svg+xml;base64,', false)
            ->assertDontSee(route('member.config.mfa.confirm'), false);

        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->logInMember($member->fresh())->get('/member/config?category=mfa')
            ->assertOk()
            ->assertSee(route('member.reauth.show', ['purpose' => 'mfa-disable']), false)
            ->assertDontSee('name="current_password"', false)
            ->assertDontSee(route('member.reauth.show', ['purpose' => 'mfa-recovery-codes']), false)
            ->assertDontSee($member->fresh()->recoveryCodes()[0], false)
            ->assertDontSee('data:image/svg+xml;base64,', false);
    }

    public function test_the_modern_detail_page_renders_each_state(): void
    {
        $member = Member::factory()->create();

        $this->logInMember($member)->get('/member/config/mfa')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('member/config/mfa')
                ->where('state', 'disabled')
                ->missing('secret'));

        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $this->logInMember($member->fresh())->get('/member/config/mfa')
            ->assertInertia(fn (Assert $page) => $page
                ->component('member/config/mfa')
                ->where('state', 'pending')
                ->where('version', 0)
                ->missing('qrCode')
                ->missing('secret'));

        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->logInMember($member->fresh())->get('/member/config/mfa')
            ->assertInertia(fn (Assert $page) => $page
                ->component('member/config/mfa')
                ->where('state', 'enabled')
                ->missing('recoveryCodesCount')
                ->missing('recoveryCodes')
                ->missing('secret'));
    }

    public function test_the_settings_hub_shows_only_the_enabled_flag(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = $this->memberWithTwoFactor();

        $response = $this->logInMember($member)->get('/member/config');

        $response->assertInertia(fn (Assert $page) => $page
            ->component('member/config')
            ->where('form.mfa.enabled', true));
        $this->assertStringNotContainsString('two_factor_secret', $response->getContent());
    }

    public function test_confirm_turns_the_factor_on_and_revokes_other_sessions(): void
    {
        $member = $this->memberWithPendingSetup();
        $this->insertOtherDeviceSession($member);

        $response = $this->logInMember($member)->post('/member/config/mfa/confirm', [
            'reauth_grant' => $this->setupGrant($member),
            'code' => $this->currentOtp($member),
        ]);

        $response->assertRedirect('/member/config?category=recoveryCodes');
        $fresh = $member->fresh();
        $this->assertNotNull($fresh->two_factor_confirmed_at);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);

        $this->get('/member/config?category=recoveryCodes')->assertSee($fresh->recoveryCodes()[0], false);
        $this->get('/member/config?category=recoveryCodes')->assertDontSee($fresh->recoveryCodes()[0], false);
    }

    public function test_confirm_with_an_invalid_code_stays_pending(): void
    {
        $member = $this->memberWithPendingSetup();
        $this->insertOtherDeviceSession($member);

        $this->logInMember($member)
            ->post('/member/config/mfa/confirm', ['reauth_grant' => $this->setupGrant($member), 'code' => 'not-a-code'])
            ->assertUnprocessable();

        $this->assertNull($member->fresh()->two_factor_confirmed_at);
        $this->assertDatabaseHas('sessions', ['id' => 'other-device-session']);
    }

    public function test_confirm_changes_nothing_without_a_pending_setup(): void
    {
        // Grants as a set-up that was cancelled, or confirmed in another tab, left them.
        $disabled = Member::factory()->create();
        $this->logInMember($disabled)
            ->post('/member/config/mfa/confirm', ['reauth_grant' => $this->grantFor($disabled, ReauthPurpose::MfaSetup, subject: 'gone'), 'code' => '000000'])
            ->assertForbidden();

        $enabled = $this->memberWithTwoFactor();
        $codes = $enabled->recoveryCodes();
        $this->logInMember($enabled)
            ->post('/member/config/mfa/confirm', ['reauth_grant' => $this->setupGrant($enabled), 'code' => $this->currentOtp($enabled)])
            ->assertRedirect('/member/config?category=mfa');
        $this->assertSame($codes, $enabled->fresh()->recoveryCodes());
    }

    public function test_disable_clears_the_factor_and_revokes_other_sessions(): void
    {
        $member = $this->memberWithTwoFactor();
        $this->insertOtherDeviceSession($member);

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertRedirect('/member/config?category=mfa');

        $fresh = $member->fresh();
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);
    }

    public function test_disable_with_nothing_set_up_revokes_nothing(): void
    {
        $member = Member::factory()->create();
        $this->insertOtherDeviceSession($member);

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password'])
            ->assertRedirect('/member/config?category=mfa');

        $this->assertDatabaseHas('sessions', ['id' => 'other-device-session']);
    }

    public function test_cancelling_a_pending_setup_clears_the_secret_without_a_password(): void
    {
        // The cancel is password-free, so a walked-up session must not be able to trigger a purge.
        $member = $this->memberWithPendingSetup();
        $this->insertOtherDeviceSession($member);

        $this->logInMember($member)->post('/member/config/mfa/disable', ['version' => '0']);

        $fresh = $member->fresh();
        $this->assertNull($fresh->two_factor_secret);
        $this->assertDatabaseHas('sessions', ['id' => 'other-device-session']);
    }

    public function test_regenerate_rotates_codes_without_revoking_sessions(): void
    {
        $member = $this->memberWithTwoFactor();
        $this->insertOtherDeviceSession($member);
        $oldCodes = $member->recoveryCodes();
        $this->captureSecurityLog();

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertRedirect('/member/config?category=recoveryCodes');

        $fresh = $member->fresh();
        $this->assertNotEquals($oldCodes, $fresh->recoveryCodes());
        $this->assertCount(8, $fresh->recoveryCodes());
        $this->assertDatabaseHas('sessions', ['id' => 'other-device-session']);
        $this->assertEquals($member->getKey(), $this->assertOneSecurityEvent('mfa.recovery_codes_regenerated')['member_id']);
    }

    public function test_regenerate_requires_a_confirmed_factor(): void
    {
        // A valid password and a code that verifies against the pending secret still 403 — the
        // controller re-checks the confirmed state under the lock before minting codes.
        $member = $this->memberWithPendingSetup();

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertForbidden();
    }

    public function test_modern_posts_redirect_to_the_modern_detail_page(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = $this->memberWithPendingSetup();

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['version' => '0'])
            ->assertRedirect('/member/config/mfa');
    }

    public function test_management_requires_authentication(): void
    {
        $this->get('/member/config/mfa')->assertRedirect('/login');
        $this->post('/member/config/mfa/confirm', ['code' => '000000'])->assertRedirect('/login');
    }

    public function test_the_secret_never_serializes_from_the_model(): void
    {
        $member = $this->memberWithTwoFactor();

        $this->assertArrayNotHasKey('two_factor_secret', $member->toArray());
        $this->assertArrayNotHasKey('two_factor_recovery_codes', $member->toArray());
    }

    public function test_regenerate_without_a_code_reports_the_code_requirement(): void
    {
        $member = $this->memberWithTwoFactor();
        $codes = $member->recoveryCodes();

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password'])
            ->assertSessionHasErrors('code');

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    public function test_regenerate_with_an_invalid_code_is_rejected(): void
    {
        $member = $this->memberWithTwoFactor();
        $codes = $member->recoveryCodes();

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => 'not-a-code'])
            ->assertSessionHasErrors('code');

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    public function test_disabling_a_live_factor_without_a_second_factor_is_rejected(): void
    {
        $member = $this->memberWithTwoFactor();

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password'])
            ->assertSessionHasErrors('code');

        $this->assertNotNull($member->fresh()->two_factor_secret);
    }

    public function test_disabling_a_live_factor_with_an_invalid_code_changes_nothing(): void
    {
        $member = $this->memberWithTwoFactor();
        $this->insertOtherDeviceSession($member);

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => 'not-a-code'])
            ->assertSessionHasErrors('code');

        $fresh = $member->fresh();
        $this->assertNotNull($fresh->two_factor_secret);
        $this->assertDatabaseHas('sessions', ['id' => 'other-device-session']);
    }

    public function test_disabling_a_live_factor_with_an_invalid_recovery_code_is_rejected(): void
    {
        $member = $this->memberWithTwoFactor();

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'recovery_code' => 'not-a-real-code'])
            ->assertSessionHasErrors('recovery_code');

        $fresh = $member->fresh();
        $this->assertNotNull($fresh->two_factor_secret);
        $this->assertCount(8, $fresh->recoveryCodes());
    }

    public function test_disabling_a_live_factor_with_a_valid_recovery_code_removes_it(): void
    {
        $member = $this->memberWithTwoFactor();
        $this->insertOtherDeviceSession($member);
        $recovery = $member->recoveryCodes()[0];

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'recovery_code' => $recovery])
            ->assertRedirect('/member/config?category=mfa');

        $fresh = $member->fresh();
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_recovery_codes);
        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);
    }

    public function test_a_wrong_password_does_not_burn_the_regenerate_code(): void
    {
        // The replay-cache pin: a wrong password fails in the FormRequest, so the code never
        // reaches (and never marks used) Fortify's TOTP replay cache — a right-password retry
        // with the same code still succeeds within the same app instance.
        $member = $this->memberWithTwoFactor();
        $oldCodes = $member->recoveryCodes();
        $code = $this->currentOtp($member);

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'wrong-password', 'code' => $code])
            ->assertSessionHasErrors('current_password')
            ->assertSessionDoesntHaveErrors('code');

        $this->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $code])
            ->assertRedirect('/member/config?category=recoveryCodes');

        $this->assertNotEquals($oldCodes, $member->fresh()->recoveryCodes());
    }

    public function test_a_wrong_password_does_not_burn_the_disable_code(): void
    {
        $member = $this->memberWithTwoFactor();
        $code = $this->currentOtp($member);

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'wrong-password', 'code' => $code])
            ->assertSessionHasErrors('current_password')
            ->assertSessionDoesntHaveErrors('code');

        $this->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $code])
            ->assertRedirect('/member/config?category=mfa');

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_a_wrong_or_missing_password_never_consumes_a_recovery_code(): void
    {
        $member = $this->memberWithTwoFactor();
        $recovery = $member->recoveryCodes()[0];

        // No password: the recovery code's presence passes, but the password rule fails before the
        // controller scans (and would consume) it.
        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['recovery_code' => $recovery])
            ->assertSessionHasErrors('current_password');

        $this->assertCount(8, $member->fresh()->recoveryCodes());

        // The same recovery code still disables once the password is supplied.
        $this->post('/member/config/mfa/disable', ['current_password' => 'password', 'recovery_code' => $recovery])
            ->assertRedirect('/member/config?category=mfa');

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_disable_prefers_a_filled_recovery_code_over_a_garbage_code(): void
    {
        $member = $this->memberWithTwoFactor();
        $recovery = $member->recoveryCodes()[0];

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', [
                'current_password' => 'password',
                'code' => 'not-a-code',
                'recovery_code' => $recovery,
            ])
            ->assertRedirect('/member/config?category=mfa');

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_the_management_posts_are_throttled_per_member(): void
    {
        $member = $this->memberWithTwoFactor();

        foreach (range(1, 5) as $i) {
            $this->logInMember($member)
                ->post('/member/config/mfa/disable', ['current_password' => 'wrong-password'])
                ->assertSessionHasErrors('current_password');
        }

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'wrong-password'])
            ->assertStatus(429);

        // The GET render is not throttled — a refresh must not spend the budget.
        $this->logInMember($member)->get('/member/config/mfa')->assertOk();
    }

    public function test_classic_shows_the_code_error_on_the_check(): void
    {
        $member = $this->memberWithTwoFactor();

        $this->logInMember($member)
            ->from('/member/reauth/mfa-disable')
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => 'not-a-code'])
            ->assertRedirect('/member/reauth/mfa-disable');

        $this->get('/member/reauth/mfa-disable')
            ->assertSeeInOrder(['id="reauth_code"', 'The authenticator app code is incorrect.'], false);
    }

    public function test_a_disable_racing_a_confirm_fails_closed(): void
    {
        // The FormRequest sees a stale pending instance, and a concurrent confirm makes the factor
        // live before the controller locks the row.
        $member = $this->memberWithPendingSetup();
        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->logInMember($member)
            ->post('/member/config/mfa/disable')
            ->assertSessionHasErrors([
                'current_password' => __('Your two-factor settings changed while this page was open. Please try again.'),
            ]);

        $fresh = $member->fresh();
        $this->assertNotNull($fresh->two_factor_secret);
        $this->assertNotNull($fresh->two_factor_confirmed_at);
    }

    public function test_a_regenerate_racing_a_disable_mints_no_orphan_codes(): void
    {
        // The FormRequest sees a stale enabled instance, and a concurrent disable removes the factor
        // before the controller locks the row.
        $member = $this->memberWithTwoFactor();
        $member->fresh()->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertForbidden();

        $this->assertNull($member->fresh()->two_factor_recovery_codes);
    }

    public function test_a_start_works_from_the_locked_row_not_the_loaded_one(): void
    {
        // Stale viewer holding a pending secret that a parallel cancel cleared: handed that instance,
        // Fortify's enable would silently no-op.
        $member = $this->memberWithPendingSetup();
        $member->fresh()->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null])->save();

        $this->logInMember($member)
            ->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])
            ->assertCreated();

        $fresh = $member->fresh();
        $this->assertNotNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_confirmed_at);
    }

    public function test_a_pending_cancel_racing_an_enable_still_clears_the_secret(): void
    {
        // Stale disabled viewer with a set-up started in parallel: a stale-instance disable would
        // no-op and strand the member unable to re-enroll.
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member->fresh(), force: true);

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['version' => '0'])
            ->assertRedirect();

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_a_rollback_after_consuming_a_recovery_code_records_nothing(): void
    {
        $this->captureSecurityLog();

        // A failure after the recovery code is spent must roll the consumption back and — because
        // the audit log defers to after-commit — record nothing.
        $this->app->bind(DisableTwoFactorAuthentication::class, fn () => new class extends DisableTwoFactorAuthentication
        {
            public function __invoke($user): void
            {
                throw new \RuntimeException('disable failed');
            }
        });

        $member = $this->memberWithTwoFactor();
        $recovery = $member->recoveryCodes()[0];

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'recovery_code' => $recovery])
            ->assertStatus(500);

        $fresh = $member->fresh();
        $this->assertNotNull($fresh->two_factor_secret);
        $this->assertCount(8, $fresh->recoveryCodes());
        $this->assertSame([], $this->securityRecords('mfa.recovery_code_used'));
    }
}
