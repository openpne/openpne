<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Auth\AdminEntry;
use App\Features\Member\Actions\AdministratorMfaResult;
use App\Features\Member\Actions\DisableMemberMfaByAdministrator;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Models\Diary;
use App\Models\Member;
use App\Notifications\Member\MfaDisabledNotification;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Contracts\Editable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Concerns\GrantsAdministratorMidway;
use Tests\TestCase;

class MemberResourceTest extends TestCase
{
    use CapturesSecurityLog, GrantsAdministratorMidway;
    use RefreshDatabase;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        // Reserve id 1 as the un-withdrawable primary member so factory subjects below get id >= 2.
        Member::factory()->create(['id' => 1]);

        $this->admin = $this->createAdmin();
        // The entry mark's proof time is read to the second.
        $this->freezeSecond();
        $this->actingAsAdmin($this->admin);
        $this->captureSecurityLog();
    }

    public function test_list_page_renders_members(): void
    {
        $members = Member::factory()->count(2)->create();

        Livewire::test(ListMembers::class)
            ->assertSuccessful()
            ->assertCanSeeTableRecords($members);
    }

    public function test_search_by_name_and_email(): void
    {
        $match = Member::factory()->create(['name' => 'Findme', 'email' => 'findme@example.test']);
        $other = Member::factory()->create(['name' => 'Unrelated', 'email' => 'nope@example.test']);

        Livewire::test(ListMembers::class)
            ->searchTable('Findme')
            ->assertCanSeeTableRecords([$match])
            ->assertCanNotSeeTableRecords([$other]);

        Livewire::test(ListMembers::class)
            ->searchTable('findme@example.test')
            ->assertCanSeeTableRecords([$match])
            ->assertCanNotSeeTableRecords([$other]);
    }

    public function test_ban_rejects_login(): void
    {
        $member = Member::factory()->create(['is_login_rejected' => false]);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('ban')->table($member));

        $member->refresh();
        $this->assertTrue($member->is_login_rejected);

        $context = $this->assertOneSecurityEvent('member.banned');
        $this->assertSame((string) $member->getKey(), $context['member_id']);
        $this->assertSame((string) $this->admin->getKey(), $context['admin_member_id']);
    }

    public function test_ban_revokes_live_sessions(): void
    {
        // The freeze flag only blocks the NEXT login; the ban must also end the sessions that
        // already exist.
        config(['session.driver' => 'database']);
        $member = Member::factory()->create(['is_login_rejected' => false]);

        DB::table('sessions')->insert([
            'id' => 'member-device', 'user_id' => $member->getKey(),
            'payload' => base64_encode('{}'), 'last_activity' => time(),
        ]);
        DB::table('sessions')->insert([
            'id' => 'operator-device', 'user_id' => $this->admin->getKey(),
            'payload' => base64_encode('{}'), 'last_activity' => time(),
        ]);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('ban')->table($member));

        $this->assertDatabaseMissing('sessions', ['id' => 'member-device']);
        $this->assertDatabaseHas('sessions', ['id' => 'operator-device']);
    }

    public function test_unban_allows_login(): void
    {
        $member = Member::factory()->create(['is_login_rejected' => true]);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('unban')->table($member));

        $member->refresh();
        $this->assertFalse($member->is_login_rejected);
    }

    public function test_delete_withdraws_the_member_and_owned_content(): void
    {
        $member = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $member->getKey()]);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('delete')->table($member))
            ->assertNotified(__('filament-actions::delete.single.notifications.deleted.title'));

        $this->assertModelMissing($member);
        $this->assertModelMissing($diary);
        $context = $this->assertOneSecurityEvent('member.withdrawn');
        $this->assertSame(['admin', (string) $this->admin->getKey()], [$context['actor'], $context['admin_member_id']]);
    }

    public function test_primary_member_cannot_be_withdrawn(): void
    {
        $primary = Member::findOrFail(1);

        $this->assertFalse(MemberResource::canDelete($primary));

        // Neither withdrawal nor login-freeze is offered for the primary member (lockout guard).
        Livewire::test(ListMembers::class)
            ->assertActionHidden(TestAction::make('delete')->table($primary))
            ->assertActionHidden(TestAction::make('ban')->table($primary));
    }

    public function test_an_administrator_is_offered_neither_withdrawal_nor_ban(): void
    {
        $admin = Member::factory()->create();
        $admin->forceFill(['admin_granted_at' => now(), 'admin_generation' => 1])->save();
        $member = Member::factory()->create();

        $this->assertFalse(MemberResource::canDelete($admin));
        Livewire::test(ListMembers::class)
            ->assertActionHidden(TestAction::make('delete')->table($admin))
            ->assertActionHidden(TestAction::make('ban')->table($admin))
            ->assertActionVisible(TestAction::make('delete')->table($member))
            ->assertActionVisible(TestAction::make('ban')->table($member));
    }

    public function test_a_grant_landing_after_the_row_was_drawn_refuses_withdrawal_and_ban_with_a_notice(): void
    {
        $member = Member::factory()->create();
        $list = Livewire::test(ListMembers::class);

        $this->grantBeforeTheLockedRead($member);
        $list->callAction(TestAction::make('delete')->table($member))
            ->assertNotified(__('An administrator cannot be withdrawn'));
        $this->assertModelExists($member);

        $member->forceFill(['admin_granted_at' => null])->save();
        $this->grantBeforeTheLockedRead($member);
        $list->callAction(TestAction::make('ban')->table($member))
            ->assertNotified(__('An administrator cannot have login rejected'));
        $this->assertFalse((bool) $member->fresh()->is_login_rejected);
    }

    public function test_the_administrator_filter_picks_out_the_role(): void
    {
        $other = Member::factory()->administrator()->create();
        $member = Member::factory()->create();

        Livewire::test(ListMembers::class)
            ->filterTable('administrator', true)
            ->assertCanSeeTableRecords([$this->admin, $other])
            ->assertCanNotSeeTableRecords([$member])
            ->filterTable('administrator', false)
            ->assertCanSeeTableRecords([$member])
            ->assertCanNotSeeTableRecords([$this->admin, $other]);
    }

    public function test_make_administrator_grants_the_role_with_the_acting_administrator_logged(): void
    {
        $member = Member::factory()->create();

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('grantAdministrator')->table($member))
            ->assertNotified(__('The member is now an administrator'));

        $this->assertTrue($member->fresh()->isAdministrator());
        $this->assertSame((string) $this->admin->getKey(), $this->assertOneSecurityEvent('admin.granted')['actor']);
    }

    public function test_make_administrator_is_offered_only_to_a_member_who_can_hold_the_role(): void
    {
        $member = Member::factory()->create();
        $rejected = Member::factory()->create(['is_login_rejected' => true]);
        $ai = Member::factory()->aiAccount($member)->create();

        Livewire::test(ListMembers::class)
            ->assertActionVisible(TestAction::make('grantAdministrator')->table($member))
            ->assertActionHidden(TestAction::make('grantAdministrator')->table($rejected))
            ->assertActionHidden(TestAction::make('grantAdministrator')->table($ai))
            ->assertActionHidden(TestAction::make('grantAdministrator')->table($this->admin));
    }

    public function test_a_grant_the_member_can_no_longer_take_says_why(): void
    {
        $member = Member::factory()->create();
        $list = Livewire::test(ListMembers::class);

        $member->forceFill(['withdrawal_started_at' => now()])->save();
        $list->callAction(TestAction::make('grantAdministrator')->table($member))
            ->assertNotified(__('The member is being withdrawn'));

        $this->assertFalse($member->fresh()->isAdministrator());
    }

    public function test_remove_administrator_revokes_another_administrator_but_never_ones_own(): void
    {
        $other = Member::factory()->administrator()->create();

        Livewire::test(ListMembers::class)
            ->assertActionHidden(TestAction::make('revokeAdministrator')->table($this->admin))
            ->assertActionHidden(TestAction::make('revokeAdministrator')->table(Member::factory()->create()))
            ->callAction(TestAction::make('revokeAdministrator')->table($other))
            ->assertNotified(__('The member is no longer an administrator'));

        $this->assertFalse($other->fresh()->isAdministrator());
        $this->assertTrue($this->admin->fresh()->isAdministrator());
        $this->assertSame((string) $this->admin->getKey(), $this->assertOneSecurityEvent('admin.revoked')['actor']);
    }

    public function test_an_administrator_who_lost_the_role_meanwhile_changes_nobody(): void
    {
        $other = Member::factory()->administrator()->create();
        $list = Livewire::test(ListMembers::class);

        $this->admin->forceFill(['admin_granted_at' => null])->save();
        $list->callAction(TestAction::make('revokeAdministrator')->table($other))
            ->assertNotified(__('You are no longer an administrator'));

        $this->assertTrue($other->fresh()->isAdministrator());
    }

    public function test_remove_mfa_is_offered_for_a_second_factor_whoever_holds_it_but_the_actor(): void
    {
        $none = Member::factory()->create();
        $pending = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($pending, force: true); // secret written, never confirmed
        $totp = $this->memberWithLiveFactor();
        $passkeyOnly = $this->memberWithPasskey();
        $noEmail = $this->memberWithPasskey();
        $noEmail->forceFill(['email' => null])->save();
        $banned = $this->memberWithLiveFactor();
        $banned->forceFill(['is_login_rejected' => true])->save();
        $otherAdmin = Member::factory()->administrator()->create();
        $this->giveLiveFactor($otherAdmin);
        $primary = Member::findOrFail(1);
        $this->giveLiveFactor($primary);
        $this->giveLiveFactor($this->admin);

        $list = Livewire::test(ListMembers::class);
        foreach ([$none, $pending, $this->admin] as $hidden) {
            $list->assertActionHidden(TestAction::make('disableMfa')->table($hidden));
        }
        foreach ([$totp, $passkeyOnly, $noEmail, $banned, $otherAdmin, $primary] as $visible) {
            $list->assertActionVisible(TestAction::make('disableMfa')->table($visible));
        }
    }

    public function test_remove_mfa_takes_every_second_factor_and_tells_the_member(): void
    {
        Notification::fake();
        $member = $this->memberWithLiveFactor();
        $this->addPasskey($member);
        $this->addPasskey($member);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('disableMfa')->table($member))
            ->assertNotified(__("The member's two-factor authentication was removed"));

        $fresh = $member->fresh();
        $this->assertNull($fresh->two_factor_secret);
        $this->assertNull($fresh->two_factor_confirmed_at);
        $this->assertNull($fresh->getAttribute('two_factor_recovery_codes'));
        $this->assertSame(0, $fresh->passkeys()->count());

        $context = $this->assertOneSecurityEvent('mfa.disabled');
        $this->assertSame(['admin', (string) $member->getKey(), (string) $this->admin->getKey()], [$context['via'], $context['member_id'], $context['admin_member_id']]);
        Notification::assertSentToTimes($member, MfaDisabledNotification::class, 1);
    }

    public function test_remove_mfa_logs_and_tells_a_member_who_holds_only_passkeys(): void
    {
        Notification::fake();
        $member = $this->memberWithPasskey();
        $member->forceFill(['two_factor_recovery_codes' => encrypt(json_encode(['aaaa-bbbb']))])->save();

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('disableMfa')->table($member));

        $this->assertSame(0, $member->passkeys()->count());
        $this->assertNull($member->fresh()->getAttribute('two_factor_recovery_codes'));
        $this->assertSame('admin', $this->assertOneSecurityEvent('mfa.disabled')['via']);
        Notification::assertSentTo($member, MfaDisabledNotification::class);
    }

    public function test_remove_mfa_mails_nobody_for_a_member_without_an_address(): void
    {
        Mail::fake();
        $member = $this->memberWithPasskey();
        $member->forceFill(['email' => null])->save();

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('disableMfa')->table($member));

        $this->assertSame(0, $member->passkeys()->count());
        $this->assertOneSecurityEvent('mfa.disabled');
        Mail::assertNothingOutgoing();
    }

    public function test_remove_mfa_ends_the_members_stored_sessions_on_the_database_driver(): void
    {
        config(['session.driver' => 'database']);
        $member = $this->memberWithPasskey();
        DB::table('sessions')->insert([
            ['id' => 'member-device', 'user_id' => $member->getKey(), 'payload' => base64_encode('{}'), 'last_activity' => time()],
            ['id' => 'operator-device', 'user_id' => $this->admin->getKey(), 'payload' => base64_encode('{}'), 'last_activity' => time()],
        ]);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('disableMfa')->table($member));

        $this->assertDatabaseMissing('sessions', ['id' => 'member-device']);
        $this->assertDatabaseHas('sessions', ['id' => 'operator-device']);
    }

    public function test_the_confirmation_says_what_happens_to_sessions_and_whether_mail_reaches_the_member(): void
    {
        $member = $this->memberWithPasskey();
        $member->forceFill(['name' => '<i>Amy</i>'])->save();
        $noEmail = $this->memberWithPasskey();
        $noEmail->forceFill(['email' => null])->save();
        $signedOut = __('Anyone signed in as the member is signed out now, though a sign-in under way at this very moment can stay.');
        $staysIn = __('Anyone already signed in as the member stays signed in.');

        config(['session.driver' => 'database']);
        Livewire::test(ListMembers::class)
            ->mountAction(TestAction::make('disableMfa')->table($member))
            ->assertMountedActionModalSee(['<i>Amy</i>', $signedOut, __('The member is told by email.')])
            ->assertMountedActionModalDontSee($staysIn);

        config(['session.driver' => 'file']);
        Livewire::test(ListMembers::class)
            ->mountAction(TestAction::make('disableMfa')->table($noEmail))
            ->assertMountedActionModalSee([$staysIn, __('The member has no email address, so no email tells them.')])
            ->assertMountedActionModalDontSee($signedOut);
    }

    public function test_the_administrator_action_refuses_the_actors_own_factors(): void
    {
        Notification::fake();
        $this->giveLiveFactor($this->admin);

        $this->assertSame(AdministratorMfaResult::OwnFactors, app(DisableMemberMfaByAdministrator::class)($this->admin, $this->admin));

        $this->assertTrue($this->admin->fresh()->hasEnabledTwoFactorAuthentication());
        $this->assertCount(0, $this->securityRecords('mfa.disabled'));
        Notification::assertNothingSent();
    }

    public function test_a_factor_gone_before_the_lock_leaves_nothing_logged_or_mailed(): void
    {
        Notification::fake();
        $member = Member::factory()->create();

        $this->assertSame(AdministratorMfaResult::NothingHeld, app(DisableMemberMfaByAdministrator::class)($member, $this->admin));

        $this->assertCount(0, $this->securityRecords('mfa.disabled'));
        Notification::assertNothingSent();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function actorRoleChanges(): array
    {
        return ['role removed' => [['admin_granted_at' => null]], 'role removed and given again' => [['admin_generation' => 99]]];
    }

    /** The change lands in the database only, as a revoke committed by another administrator would. */
    #[DataProvider('actorRoleChanges')]
    public function test_an_administrator_whose_role_changed_meanwhile_removes_no_factor(array $change): void
    {
        Notification::fake();
        $member = $this->memberWithPasskey();
        $list = Livewire::test(ListMembers::class);

        Member::whereKey($this->admin->getKey())->update($change);
        $list->callAction(TestAction::make('disableMfa')->table($member))
            ->assertNotified(__('You are no longer an administrator'));

        $this->assertUnchanged($member);
        Notification::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function freshEntryActions(): array
    {
        return ['make administrator' => ['grantAdministrator'], 'remove two-factor' => ['disableMfa']];
    }

    #[DataProvider('freshEntryActions')]
    public function test_a_proof_older_than_the_window_sends_the_click_to_the_entry_and_back(string $action): void
    {
        $member = $this->memberWithPasskey();
        session()->put('_previous.url', url('/admin/members?page=2'));
        $this->travel(16)->minutes();

        Livewire::test(ListMembers::class)
            ->mountAction(TestAction::make($action)->table($member))
            ->assertActionNotMounted(TestAction::make($action)->table($member))
            ->assertRedirect(route('member.admin_entry', ['again' => 1]));

        $this->assertSame(url('/admin/members?page=2'), session('url.intended'));
        $this->assertUnchanged($member);
    }

    #[DataProvider('freshEntryActions')]
    public function test_a_modal_left_open_past_the_window_changes_nothing_on_confirm(string $action): void
    {
        $member = $this->memberWithPasskey();
        $list = Livewire::test(ListMembers::class)
            ->mountAction(TestAction::make($action)->table($member))
            ->assertActionMounted(TestAction::make($action)->table($member));

        $this->travel(16)->minutes();
        $list->callMountedAction()->assertRedirect(route('member.admin_entry', ['again' => 1]));

        $this->assertUnchanged($member);
    }

    #[DataProvider('freshEntryActions')]
    public function test_a_mark_from_before_the_proof_time_was_kept_is_never_fresh(string $action): void
    {
        $member = $this->memberWithPasskey();
        session()->forget(AdminEntry::SESSION_KEY.'.proven_at');

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make($action)->table($member))
            ->assertRedirect(route('member.admin_entry', ['again' => 1]));

        $this->assertUnchanged($member);
    }

    #[DataProvider('freshEntryActions')]
    public function test_a_proof_stamped_further_ahead_than_the_clock_skew_is_not_fresh(string $action): void
    {
        $member = $this->memberWithPasskey();
        session()->put(AdminEntry::SESSION_KEY.'.proven_at', now()->getTimestamp() + 61);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make($action)->table($member))
            ->assertRedirect(route('member.admin_entry', ['again' => 1]));

        $this->assertUnchanged($member);
    }

    #[DataProvider('freshEntryActions')]
    public function test_a_proof_stamped_ahead_within_the_clock_skew_is_fresh(string $action): void
    {
        $member = $this->memberWithPasskey();
        session()->put(AdminEntry::SESSION_KEY.'.proven_at', now()->getTimestamp() + 60);

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make($action)->table($member))
            ->assertNoRedirect();

        $this->assertTrue($action === 'grantAdministrator' ? $member->fresh()->isAdministrator() : $member->passkeys()->doesntExist());
    }

    #[DataProvider('freshEntryActions')]
    public function test_a_proof_inside_the_window_lets_the_action_through(string $action): void
    {
        $member = $this->memberWithPasskey();
        $this->travel(15)->minutes();

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make($action)->table($member))
            ->assertNoRedirect();

        $this->assertTrue($action === 'grantAdministrator' ? $member->fresh()->isAdministrator() : $member->passkeys()->doesntExist());
    }

    public function test_removing_the_role_asks_for_no_fresh_proof(): void
    {
        $other = Member::factory()->administrator()->create();
        $this->travel(60)->minutes();

        Livewire::test(ListMembers::class)
            ->callAction(TestAction::make('revokeAdministrator')->table($other))
            ->assertNoRedirect();

        $this->assertFalse($other->fresh()->isAdministrator());
    }

    public function test_the_member_resource_offers_no_way_to_set_a_members_address_password_or_session(): void
    {
        $this->assertSame(['index'], array_keys(MemberResource::getPages()));

        $list = Livewire::test(ListMembers::class)->instance();
        $table = $list->getTable();
        $actions = array_keys($table->getFlatActions());
        sort($actions);
        $this->assertSame(['ban', 'delete', 'disableMfa', 'grantAdministrator', 'revokeAdministrator', 'unban'], $actions);
        $this->assertSame([], $table->getFlatBulkActions());
        $this->assertSame([], $list->getCachedHeaderActions());
        $this->assertSame([], array_keys(array_filter($table->getColumns(), fn (Column $column): bool => $column instanceof Editable)));
    }

    public function test_two_factor_column_reflects_either_second_factor(): void
    {
        $live = $this->memberWithLiveFactor();
        $keyed = Member::factory()->create();
        $keyed->passkeys()->create(['name' => 'phone', 'credential_id' => 'AbC', 'credential' => []]);
        $off = Member::factory()->create();

        Livewire::test(ListMembers::class)
            ->assertTableColumnStateSet('two_factor', true, $live)
            ->assertTableColumnStateSet('two_factor', true, $keyed)
            ->assertTableColumnStateSet('two_factor', false, $off);
    }

    public function test_last_login_column_takes_the_panel_format_and_is_empty_for_a_member_never_logged_in(): void
    {
        $recent = Member::factory()->create(['last_login_at' => '2026-08-10 09:05:30']);
        $never = Member::factory()->create();

        Livewire::test(ListMembers::class)
            ->assertTableColumnFormattedStateSet('last_login_at', '2026-08-10 09:05', $recent)
            ->assertTableColumnStateSet('last_login_at', null, $never)
            ->sortTable('last_login_at', 'desc')
            ->assertCanSeeTableRecords([$recent, $never], inOrder: true);
    }

    private function assertUnchanged(Member $member): void
    {
        $this->assertFalse($member->fresh()->isAdministrator());
        $this->assertSame(1, $member->passkeys()->count());
        $this->assertCount(0, $this->securityRecords('mfa.disabled'));
    }

    private function memberWithPasskey(): Member
    {
        $member = Member::factory()->create();
        $this->addPasskey($member);

        return $member;
    }

    private function addPasskey(Member $member): void
    {
        $member->passkeys()->create(['name' => 'key', 'credential_id' => Str::random(16), 'credential' => []]);
    }

    /** A member with a confirmed (live) two-factor factor and a registered address. */
    private function memberWithLiveFactor(): Member
    {
        $member = Member::factory()->create();
        $this->giveLiveFactor($member);

        return $member;
    }

    private function giveLiveFactor(Member $member): void
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();
    }
}
