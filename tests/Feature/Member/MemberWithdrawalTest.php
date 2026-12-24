<?php

namespace Tests\Feature\Member;

use App\Admin\Members\MemberOperation;
use App\Auth\Reauth\ReauthPurpose;
use App\Events\MemberWithdrawn;
use App\Features\Member\Actions\WithdrawalStarted;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Member;
use App\Models\ReauthGrant;
use App\Session\MemberSessionLifetime;
use App\Support\Surface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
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

    public function test_a_second_press_during_the_purge_says_the_withdrawal_is_under_way(): void
    {
        config(['session.driver' => 'database']);
        Event::fake([MemberWithdrawn::class]);
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        $id = Str::random(40);
        $this->withCookie(config('session.cookie'), $id)->logInMember($member)->get('/member/config')->assertOk();
        $grant = $this->grantFor($member, ReauthPurpose::Withdrawal);
        session()->save();
        $this->app['auth']->forgetGuards();

        // What the second press finds: the session row as it is stored while the first is purging.
        $stored = null;
        $purge = function () use ($id, &$stored): never {
            $stored = DB::table('sessions')->find($id);

            throw new \RuntimeException('Purging failed.');
        };
        $this->mock(WithdrawMember::class, fn ($mock) => $mock->makePartial()->shouldReceive('purge')->once()->andReturnUsing($purge));
        $this->post('/member/config/withdrawal', ['reauth_grant' => $grant, 'confirm' => '1'])->assertServerError();
        $this->assertNotNull($stored);

        // Signed out from the start on, whatever becomes of the request that purges.
        $restore = function () use ($id, &$stored): void {
            DB::table('sessions')->where('id', $id)->delete();
            DB::table('sessions')->insert((array) $stored);
            $this->app['auth']->forgetGuards();
        };
        $restore();
        $this->get('/member/config')->assertRedirect(route('login'))->assertSessionHas('status', __('Please login to visit this page'));

        // After that page, as another tab's request may come first, then straight from the row, and by a client-side visit.
        foreach ([[false, []], [true, []], [true, ['X-Inertia' => 'true']]] as [$fresh, $headers]) {
            if ($fresh) {
                $restore();
            }
            $this->app['auth']->forgetGuards();
            $response = $this->post('/member/config/withdrawal', ['reauth_grant' => $grant, 'confirm' => '1'], $headers);
            $response->assertRedirect(route('login'))->assertSessionHas('status', __('The withdrawal of this account has already started. If it does not finish, ask the site administrator.'));

            $this->assertGuest('member');
            $this->assertNotSame($id, session()->getId()); // the first press ends that one when its purge is done
        }
        $this->withCookie(config('session.cookie'), session()->getId());
        $this->app['auth']->forgetGuards();
        $this->post('/member/config/withdrawal', ['reauth_grant' => $grant, 'confirm' => '1'])
            ->assertRedirect(route('login'))->assertSessionHas('status', WithdrawalStarted::notice());
        $this->assertModelExists($member);
        Event::assertNotDispatched(MemberWithdrawn::class);
    }

    public function test_the_withdrawal_notice_is_only_for_a_login_its_start_ended(): void
    {
        $press = function (): void {
            $this->app['auth']->forgetGuards();
            $this->post('/member/config/withdrawal', ['confirm' => '1'])->assertRedirect(route('login'))
                ->assertSessionHas('status', __('Please login to visit this page'));
        };
        Member::factory()->create(['id' => 1]);
        [$revoked, $withdrawing, $next] = Member::factory()->count(3)->create()->all();

        $this->logInMember($revoked);
        $revoked->increment('session_generation');
        $press();

        $this->logInMember($withdrawing);
        app(WithdrawMember::class)->start($withdrawing->fresh());
        $this->app['auth']->forgetGuards();
        $this->get('/member/config')->assertRedirect(route('login'));
        $this->assertTrue(session(Auth::guard('member')->withdrawalStartedKey()));

        // The next person on this device, whose own login then passes its absolute lifetime.
        $this->logInMember($next);
        $this->travel(MemberSessionLifetime::absoluteMinutes() + 1)->minutes();
        $press();
    }

    public function test_the_start_ends_the_members_push_devices(): void
    {
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        $member->updatePushSubscription('https://push.example/device', 'key', 'token');

        app(WithdrawMember::class)->start($member);

        $this->assertSame(0, $member->pushSubscriptions()->count());
    }

    public function test_a_press_past_the_door_when_another_starts_the_withdrawal_says_it_is_under_way(): void
    {
        Event::fake([MemberWithdrawn::class]);
        Member::factory()->create(['id' => 1]);
        $member = Member::factory()->create();
        $this->logInMember($member);
        $grant = $this->grantFor($member, ReauthPurpose::Withdrawal);

        $started = false;
        DB::connection()->beforeStartingTransaction(function () use (&$started, $member): void {
            if (! $started) {
                $started = true;
                app(WithdrawMember::class)->start($member->fresh());
            }
        });
        $this->post('/member/config/withdrawal', ['reauth_grant' => $grant, 'confirm' => '1'])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', __('The withdrawal of this account has already started. If it does not finish, ask the site administrator.'));

        $this->assertTrue($started);
        $this->assertGuest('member');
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

        $this->assertTrue(MemberOperation::Withdraw->isOfferedOn($member->fresh(), Member::findOrFail(1)));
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
            ->assertSessionHasErrors(['confirm' => 'Tick the box to withdraw.']);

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

    /** A group shared only with the member's own AI accounts goes too, which "you are the only member of" does not say. */
    public function test_only_an_owner_of_ai_accounts_is_told_they_go_too(): void
    {
        $member = Member::factory()->create();
        $owner = Member::factory()->create();
        Member::factory()->aiAccount($owner)->create();
        $told = 'Your AI accounts are deleted with you';

        $this->actingAs($member)->get('/member/config/withdrawal')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ownsAiAccounts', false));
        $this->actingAs($owner)->get('/member/config/withdrawal')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ownsAiAccounts', true));

        config(['openpne.surface_mode' => 'classic_only']);
        $this->actingAs($member)->get('/member/config?category=withdrawal')->assertOk()->assertDontSee($told);
        $this->actingAs($owner)->get('/member/config?category=withdrawal')->assertOk()->assertSee($told);
    }
}
