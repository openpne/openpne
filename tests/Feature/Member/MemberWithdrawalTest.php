<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Events\MemberWithdrawn;
use App\Features\Member\Actions\WithdrawMember;
use App\Filament\Resources\Members\MemberResource;
use App\Models\Member;
use App\Models\ReauthGrant;
use App\Support\Surface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia;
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

    public function test_a_resent_grant_answers_that_the_withdrawal_is_under_way(): void
    {
        Event::fake([MemberWithdrawn::class]);
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        $this->actingAs($member);
        $grant = $this->grantFor($member, ReauthPurpose::Withdrawal);
        // The first press has committed its start and is still purging.
        ReauthGrant::whereKey($grant)->update(['used_at' => now()->getTimestamp()]);
        $member->forceFill(['withdrawal_started_at' => now()])->save();

        $this->post('/member/config/withdrawal', ['reauth_grant' => $grant, 'confirm' => '1'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', __('The withdrawal of this account has already started. If it does not finish, ask the site administrator.'));

        $this->assertGuest('member');
        $this->assertModelExists($member);
        Event::assertNotDispatched(MemberWithdrawn::class);
    }

    public function test_another_login_cannot_start_the_withdrawal_again(): void
    {
        Event::fake([MemberWithdrawn::class]);
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        $this->actingAs($member);
        $grant = $this->grantFor($member, ReauthPurpose::Withdrawal);
        $member->forceFill(['withdrawal_started_at' => now()])->save();

        $this->post('/member/config/withdrawal', ['reauth_grant' => $grant, 'confirm' => '1'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', __('The withdrawal of this account has already started. If it does not finish, ask the site administrator.'));

        $this->assertNull(ReauthGrant::findOrFail($grant)->used_at);
        $this->assertModelExists($member);
        Event::assertNotDispatched(MemberWithdrawn::class);
    }

    public function test_a_withdrawal_that_stopped_part_way_is_left_to_the_admin_panel(): void
    {
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create(['withdrawal_started_at' => now()]);
        $started = 'The withdrawal of this account has already started. If it does not finish, ask the site administrator.';

        $this->logInMember($member)->get('/member/config/withdrawal')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('withdrawalStarted', true)->where('withdrawable', false));
        $this->postJson('/member/reauth/withdrawal', ['current_password' => 'password'])->assertNotFound();
        $member->setPreferredSurface(Surface::Classic);
        $this->get('/member/config?category=withdrawal')->assertSee($started)->assertDontSee('Proceed to withdrawal');
        $this->assertDatabaseCount('reauth_grants', 0);

        $this->assertTrue(MemberResource::canDelete($member->fresh()));
        app(WithdrawMember::class)($member->fresh());

        $this->assertModelMissing($member);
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
        $this->assertAuthenticatedAs($primary, 'member');
        $this->assertNull(ReauthGrant::sole()->used_at);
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
        $this->assertNull(ReauthGrant::sole()->used_at);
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

    public function test_another_device_is_signed_out_while_the_purge_has_not_finished(): void
    {
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        $this->logInMember($member);
        $otherDevice = session()->all();
        $this->mock(WithdrawMember::class, fn ($mock) => $mock->makePartial()->shouldReceive('purge')->andThrow(new \RuntimeException('Purging failed.')));

        $this->post('/member/config/withdrawal', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::Withdrawal), 'confirm' => '1'])
            ->assertServerError();
        $this->assertNotNull($member->fresh()->withdrawal_started_at);

        $this->app['auth']->forgetGuards();
        $this->withSession($otherDevice)->get('/member/config')->assertRedirect('/login');
    }

    public function test_the_rows_on_a_separate_session_connection_go_with_the_member(): void
    {
        config(['database.connections.sessions_elsewhere' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        Schema::connection('sessions_elsewhere')->create('sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->unsignedBigInteger('user_id')->nullable();
        });
        config(['session.driver' => 'database', 'session.connection' => 'sessions_elsewhere']);
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        DB::connection('sessions_elsewhere')->table('sessions')->insert([['id' => 'theirs', 'user_id' => $member->id], ['id' => 'other', 'user_id' => 1]]);

        app(WithdrawMember::class)($member);

        $this->assertSame(['other'], DB::connection('sessions_elsewhere')->table('sessions')->pluck('id')->all());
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
