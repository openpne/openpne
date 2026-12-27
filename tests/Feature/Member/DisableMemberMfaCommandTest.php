<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Models\Member;
use App\Notifications\Member\MfaDisabledNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

/** The pins below fix the command's observed behavior against the shared ForceDisableMemberMfa core. */
class DisableMemberMfaCommandTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    public function test_it_disables_mfa_and_revokes_sessions(): void
    {
        config(['session.driver' => 'database']);
        $member = Member::factory()->create(['email' => 'amy@example.com']);
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        DB::table('sessions')->insert([
            'id' => 'device', 'user_id' => $member->getKey(),
            'payload' => base64_encode('{}'), 'last_activity' => now()->getTimestamp(),
        ]);

        // The email argument is canonicalized like the login form's (stored emails are lowercase).
        $this->artisan('openpne:member:disable-mfa', ['member' => 'AMY@example.com'])
            ->expectsOutputToContain('their sessions revoked')
            ->assertSuccessful();

        $member->refresh();
        $this->assertNull($member->two_factor_secret);
        $this->assertNull($member->two_factor_recovery_codes);
        $this->assertNull($member->two_factor_confirmed_at);
        $this->assertDatabaseMissing('sessions', ['id' => 'device']);
    }

    public function test_off_the_database_driver_it_revokes_sessions_too(): void
    {
        config(['session.driver' => 'file']);
        $member = Member::factory()->create(['email' => 'amy@example.com']);

        $this->artisan('openpne:member:disable-mfa', ['member' => 'amy@example.com'])
            ->expectsOutputToContain('their sessions revoked')
            ->assertSuccessful();

        $this->assertSame(1, (int) $member->fresh()->session_generation);
    }

    public function test_it_fails_for_an_unknown_email(): void
    {
        $this->artisan('openpne:member:disable-mfa', ['member' => 'ghost@example.com'])->assertFailed();
    }

    public function test_it_alerts_the_member_when_a_live_factor_was_removed(): void
    {
        Notification::fake();
        $member = Member::factory()->create(['email' => 'amy@example.com']);
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->artisan('openpne:member:disable-mfa', ['member' => 'amy@example.com'])->assertSuccessful();

        Notification::assertSentTo($member, MfaDisabledNotification::class);
    }

    public function test_it_sends_no_alert_when_no_live_factor_was_present(): void
    {
        Notification::fake();
        $member = Member::factory()->create(['email' => 'amy@example.com']);
        app(EnableTwoFactorAuthentication::class)($member, force: true);

        $this->artisan('openpne:member:disable-mfa', ['member' => 'amy@example.com'])->assertSuccessful();

        Notification::assertNotSentTo($member, MfaDisabledNotification::class);
    }

    public function test_it_logs_the_disable_via_cli(): void
    {
        $this->captureSecurityLog();
        $member = Member::factory()->create(['email' => 'amy@example.com']);
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->artisan('openpne:member:disable-mfa', ['member' => 'amy@example.com'])->assertSuccessful();

        $context = $this->assertOneSecurityEvent('mfa.disabled');
        $this->assertSame('cli', $context['via']);
        $this->assertSame((string) $member->getKey(), $context['member_id']);
    }

    public function test_it_revokes_all_sessions_even_for_a_pending_setup(): void
    {
        // Pinned because ForceDisableMemberMfa revokes unconditionally, with or without a live factor.
        config(['session.driver' => 'database']);
        $member = Member::factory()->create(['email' => 'amy@example.com']);
        app(EnableTwoFactorAuthentication::class)($member, force: true); // pending, never confirmed

        DB::table('sessions')->insert([
            'id' => 'device', 'user_id' => $member->getKey(),
            'payload' => base64_encode('{}'), 'last_activity' => now()->getTimestamp(),
        ]);

        $this->artisan('openpne:member:disable-mfa', ['member' => 'amy@example.com'])->assertSuccessful();

        $this->assertDatabaseMissing('sessions', ['id' => 'device']);
    }

    public function test_it_removes_the_passkeys_and_codes_of_a_member_who_holds_only_passkeys(): void
    {
        Notification::fake();
        $this->captureSecurityLog();
        $member = Member::factory()->create(['email' => 'amy@example.com']);
        $member->passkeys()->create(['name' => 'a', 'credential_id' => Str::random(16), 'credential' => []]);
        $member->passkeys()->create(['name' => 'b', 'credential_id' => Str::random(16), 'credential' => []]);
        $member->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(['aaaa-bbbb']))])->save();

        $this->artisan('openpne:member:disable-mfa', ['member' => 'amy@example.com'])->assertSuccessful();

        $this->assertSame(0, $member->passkeys()->count());
        $this->assertNull($member->fresh()->getAttribute('two_factor_recovery_codes'));
        $this->assertSame('cli', $this->assertOneSecurityEvent('mfa.disabled')['via']);
        Notification::assertSentTo($member, MfaDisabledNotification::class);
    }
}
