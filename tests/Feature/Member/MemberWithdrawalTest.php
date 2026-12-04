<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Models\Member;
use App\Models\ReauthGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Concerns\GrantsAdministratorMidway;
use Tests\TestCase;

class MemberWithdrawalTest extends TestCase
{
    use CapturesSecurityLog, GrantsAdministratorMidway;
    use RefreshDatabase;

    public function test_a_guest_cannot_post_the_withdrawal(): void
    {
        $this->post('/member/config/withdrawal', ['current_password' => 'password', 'confirm' => '1'])
            ->assertRedirect('/login');
    }

    public function test_withdrawing_deletes_the_member_and_logs_out(): void
    {
        Member::factory()->create(['id' => 1]); // reserve the un-withdrawable primary
        $member = Member::factory()->create();
        $this->actingAs($member);

        $this->post('/member/config/withdrawal', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::Withdrawal), 'confirm' => '1'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', __('Your account has been deleted.'));

        $this->assertDatabaseMissing('members', ['id' => $member->id]);
        $this->get('/member/config')->assertRedirect('/login'); // logged out
    }

    public function test_withdrawing_without_a_grant_starts_the_identity_check_again(): void
    {
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/withdrawal', [
            'current_password' => 'password',
            'confirm' => '1',
        ])->assertRedirect(route('member.reauth.show', ['purpose' => 'withdrawal']))->assertSessionHasErrors('reauth');

        $this->assertModelExists($member);
        $this->assertNull($member->fresh()->withdrawal_started_at);
    }

    public function test_a_used_grant_answers_that_the_account_was_deleted(): void
    {
        // The save that used the grant has started the withdrawal and is still purging.
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        $this->actingAs($member);
        $grant = $this->grantFor($member, ReauthPurpose::Withdrawal);
        ReauthGrant::whereKey($grant)->update(['used_at' => now()->getTimestamp()]);
        $member->forceFill(['withdrawal_started_at' => now()])->save();

        $this->post('/member/config/withdrawal', ['reauth_grant' => $grant, 'confirm' => '1'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', __('Your account has been deleted.'));

        $this->assertGuest('member');
        $this->assertModelExists($member);
    }

    public function test_the_identity_check_refuses_who_cannot_withdraw(): void
    {
        $primary = Member::factory()->create(['id' => 1]);
        $admin = Member::factory()->create();
        $admin->forceFill(['admin_granted_at' => now(), 'admin_generation' => 1])->save();

        foreach ([$primary, $admin] as $member) {
            $this->logInMember($member)->postJson('/member/reauth/withdrawal', ['current_password' => 'password'])->assertNotFound();
            $this->get(route('member.reauth.show', ['purpose' => 'withdrawal']))->assertNotFound();
        }

        $this->assertDatabaseCount('reauth_grants', 0);
    }

    public function test_withdrawing_requires_the_confirmation_checkbox(): void
    {
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();

        $grant = $this->grantFor($member, ReauthPurpose::Withdrawal);
        $this->actingAs($member)->post('/member/config/withdrawal', ['reauth_grant' => $grant])
            ->assertSessionHasErrors('confirm');

        $this->assertModelExists($member);
        $this->assertNull(ReauthGrant::findOrFail($grant)->used_at);
    }

    public function test_the_primary_member_cannot_withdraw(): void
    {
        // id 1 is never withdrawable; rejected before the service so it is a 403, not a 500.
        $primary = Member::factory()->create(['id' => 1]);

        $this->actingAs($primary)->post('/member/config/withdrawal', [
            'reauth_grant' => $this->grantFor($primary, ReauthPurpose::Withdrawal),
            'confirm' => '1',
        ])->assertForbidden();

        $this->assertModelExists($primary);
    }

    public function test_an_administrator_cannot_withdraw(): void
    {
        Member::factory()->create(['id' => 1]);
        $admin = Member::factory()->create();
        $admin->forceFill(['admin_granted_at' => now(), 'admin_generation' => 1])->save();

        $this->actingAs($admin)->post('/member/config/withdrawal', [
            'reauth_grant' => $this->grantFor($admin, ReauthPurpose::Withdrawal),
            'confirm' => '1',
        ])->assertForbidden();

        $this->assertModelExists($admin);
        $this->assertAuthenticatedAs($admin, 'member');
    }

    public function test_a_grant_landing_after_the_request_was_authorized_withdraws_nothing(): void
    {
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();

        $this->actingAs($member);
        $grant = $this->grantFor($member, ReauthPurpose::Withdrawal);

        $this->grantBeforeTheLockedRead($member);
        $this->post('/member/config/withdrawal', ['reauth_grant' => $grant, 'confirm' => '1'])->assertForbidden();

        // Refused inside the transaction that claims: the grant and the login both stay.
        $this->assertModelExists($member);
        $this->assertNull($member->fresh()->withdrawal_started_at);
        $this->assertNull(ReauthGrant::findOrFail($grant)->used_at);
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_the_leave_url_redirects_to_the_withdrawal_category(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/leave')
            ->assertRedirect(route('member.config', ['category' => 'withdrawal']));
    }

    public function test_withdrawing_purges_the_members_database_sessions(): void
    {
        // sessions.user_id has no FK, so deleting the member leaves rows behind; on the database driver
        // the withdrawal purges the member's other-device sessions outright.
        config()->set('session.driver', 'database');
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        DB::table('sessions')->insert([
            'id' => 'other-device-session',
            'user_id' => $member->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'agent',
            'payload' => 'x',
            'last_activity' => 1700000000,
        ]);

        $this->actingAs($member)->post('/member/config/withdrawal', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::Withdrawal),
            'confirm' => '1',
        ])->assertRedirect(route('login'));

        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);
    }

    public function test_the_classic_page_offers_what_the_member_can_do(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $primary = Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        $start = 'action="'.route('member.reauth.show', ['purpose' => 'withdrawal']).'"';
        $cannot = "This account cannot withdraw: it is an administrator or the site's first member.";

        $this->actingAs($primary)->get('/member/config?category=withdrawal')->assertOk()
            ->assertSee($cannot)->assertDontSee($start, false);

        $this->actingAs($member)->get('/member/config?category=withdrawal')->assertOk()
            ->assertSee($start, false)->assertDontSee($cannot)->assertDontSee('name="confirm"', false);

        $grant = $this->grantFor($member, ReauthPurpose::Withdrawal);
        $this->get('/member/config?category=withdrawal')->assertOk()
            ->assertSee('name="reauth_grant" value="'.$grant.'"', false)
            ->assertSee('name="confirm"', false)
            ->assertDontSee($start, false);
    }
}
