<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Auth\AdminEntry;
use App\Features\Member\Actions\AdministratorMfaResult;
use App\Features\Member\Actions\DisableMemberMfaByAdministrator;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Http\Middleware\LoadAdminRealmInFull;
use App\Models\Diary;
use App\Models\Member;
use App\Notifications\Member\MfaDisabledNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Concerns\GrantsAdministratorMidway;
use Tests\TestCase;

/** What an administrator does to a member from the member list. */
class MemberOperationsTest extends TestCase
{
    use CapturesSecurityLog, GrantsAdministratorMidway;
    use RefreshDatabase;

    private const LIST = '/admin/members?q=example&page=2';

    private const VISIT = ['X-Inertia' => 'true', LoadAdminRealmInFull::ADMIN_APP => '1'];

    private Member $primary;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        // Reserve id 1 as the un-withdrawable primary member so the subjects below get id >= 2.
        $this->primary = Member::factory()->create(['id' => 1]);
        $this->admin = $this->createAdmin();
        // The entry mark's proof time is read to the second.
        $this->freezeSecond();
        $this->actingAsAdmin($this->admin);
        $this->captureSecurityLog();
    }

    public function test_reject_login_shuts_the_member_out_and_allow_login_lets_them_back(): void
    {
        $member = Member::factory()->create();

        $this->operate($member, 'reject-login')->assertRedirect(self::LIST)->assertSessionHas('status', __('The member can no longer log in'));

        $this->assertTrue($member->fresh()->is_login_rejected);
        $context = $this->assertOneSecurityEvent('member.banned');
        $this->assertSame([(string) $member->getKey(), (string) $this->admin->getKey()], [$context['member_id'], $context['admin_member_id']]);

        $this->operate($member, 'allow-login')->assertSessionHas('status', __('The member can log in again'));
        $this->assertFalse($member->fresh()->is_login_rejected);
    }

    public function test_withdraw_takes_the_member_and_owned_content(): void
    {
        $member = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $member->getKey()]);

        $this->operate($member, 'withdraw')->assertRedirect(self::LIST)->assertSessionHas('status', __('The member was withdrawn'));

        $this->assertModelMissing($member);
        $this->assertModelMissing($diary);
        $context = $this->assertOneSecurityEvent('member.withdrawn');
        $this->assertSame(['admin', (string) $this->admin->getKey()], [$context['actor'], $context['admin_member_id']]);
        $this->operate($member, 'withdraw')->assertRedirect(self::LIST)->assertSessionHas('error', __('The member no longer exists'));
    }

    public function test_an_operation_the_list_does_not_offer_is_refused_when_asked_for_all_the_same(): void
    {
        $other = Member::factory()->administrator()->create();
        $rejected = Member::factory()->create(['is_login_rejected' => true]);
        $ai = Member::factory()->aiAccount($rejected)->create();
        $this->giveLiveFactor($this->admin);

        foreach ([
            [$this->primary, 'reject-login'], [$this->primary, 'withdraw'],
            [$other, 'reject-login'], [$other, 'withdraw'],
            [$rejected, 'grant-administrator'], [$ai, 'grant-administrator'],
            [$this->admin, 'revoke-administrator'], [$this->admin, 'remove-second-factor'], [$this->admin, 'withdraw'],
        ] as [$member, $operation]) {
            $this->operate($member, $operation)->assertSessionHas('error')->assertSessionMissing('status');
        }

        $this->assertDatabaseCount('members', 5);
        $this->assertSame([$rejected->id], Member::where('is_login_rejected', true)->pluck('id')->all());
        $this->assertSame([$this->admin->id, $other->id], Member::whereNotNull('admin_granted_at')->orderBy('id')->pluck('id')->all());
        $this->assertTrue($this->admin->fresh()->hasEnabledTwoFactorAuthentication());
    }

    public function test_there_is_no_operation_that_sets_a_members_address_password_or_session(): void
    {
        $member = Member::factory()->create();

        foreach (['email', 'password', 'login', 'impersonate'] as $operation) {
            $this->operate($member, $operation)->assertMethodNotAllowed();
        }
        $this->get("/admin/members/{$member->id}")->assertNotFound();
        $this->put('/admin/members', ['email' => 'mine@example.test'])->assertMethodNotAllowed();
        $this->assertSame($member->email, $member->fresh()->email);
    }

    public function test_a_member_without_the_role_operates_on_nobody(): void
    {
        $member = Member::factory()->create();

        $this->actingAs(Member::factory()->create(), 'member')->operate($member, 'withdraw')->assertForbidden();
        $this->assertModelExists($member);
        $this->from(url(self::LIST))->post('/admin/members/999999/withdraw')->assertForbidden();
    }

    public function test_a_grant_landing_after_the_member_was_read_refuses_withdrawal_and_rejection(): void
    {
        $member = Member::factory()->create();

        $this->grantBeforeTheLockedRead($member);
        $this->operate($member, 'withdraw')->assertSessionHas('error', __('An administrator cannot be withdrawn'));
        $this->assertModelExists($member);

        Member::whereKey($member->getKey())->update(['admin_granted_at' => null]);
        $this->grantBeforeTheLockedRead($member);
        $this->operate($member, 'reject-login')->assertSessionHas('error', __('An administrator cannot have login rejected'));
        $this->assertFalse((bool) $member->fresh()->is_login_rejected);
    }

    public function test_make_administrator_grants_the_role_with_the_acting_administrator_logged(): void
    {
        $member = Member::factory()->create();

        $this->operate($member, 'grant-administrator')->assertSessionHas('status', __('The member is now an administrator'));

        $this->assertTrue($member->fresh()->isAdministrator());
        $this->assertSame((string) $this->admin->getKey(), $this->assertOneSecurityEvent('admin.granted')['actor']);
    }

    public function test_a_grant_the_member_can_no_longer_take_says_why(): void
    {
        $member = Member::factory()->create(['withdrawal_started_at' => now()]);

        $this->operate($member, 'grant-administrator')->assertSessionHas('error', __('The member is being withdrawn'));

        $this->assertFalse($member->fresh()->isAdministrator());
    }

    public function test_remove_administrator_revokes_another_administrator_without_a_fresh_proof(): void
    {
        $other = Member::factory()->administrator()->create();
        $this->travel(60)->minutes();

        $this->operate($other, 'revoke-administrator')->assertSessionHas('status', __('The member is no longer an administrator'));

        $this->assertFalse($other->fresh()->isAdministrator());
        $this->assertSame((string) $this->admin->getKey(), $this->assertOneSecurityEvent('admin.revoked')['actor']);
    }

    public function test_remove_mfa_takes_every_second_factor_and_tells_the_member(): void
    {
        Notification::fake();
        $member = $this->memberWithLiveFactor();
        $this->addPasskey($member);
        $this->addPasskey($member);

        $this->operate($member, 'remove-second-factor')->assertSessionHas('status', __("The member's two-factor authentication was removed"));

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

        $this->operate($member, 'remove-second-factor')->assertSessionHas('status');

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

        $this->operate($member, 'remove-second-factor')->assertSessionHas('status');

        $this->assertSame(0, $member->passkeys()->count());
        $this->assertOneSecurityEvent('mfa.disabled');
        Mail::assertNothingOutgoing();
    }

    /** By the actions alone, as the request itself would need its own session in that table. */
    public function test_rejecting_login_and_removing_mfa_end_the_members_stored_sessions(): void
    {
        config(['session.driver' => 'database']);
        foreach ([RejectMemberLogin::class, DisableMemberMfaByAdministrator::class] as $action) {
            $member = $this->memberWithPasskey();
            DB::table('sessions')->insert(array_map(static fn (Member $of): array => [
                'id' => "{$action} {$of->id}", 'user_id' => $of->id, 'payload' => base64_encode('{}'), 'last_activity' => time(),
            ], [$member, $this->admin]));

            app($action)($member, $this->admin);

            $this->assertDatabaseMissing('sessions', ['user_id' => $member->id]);
            $this->assertDatabaseHas('sessions', ['id' => "{$action} {$this->admin->id}"]);
        }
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

    /** The change lands in the database only, as a revoke committed by another administrator after the gate let this one in. */
    #[DataProvider('actorRoleChanges')]
    public function test_an_administrator_whose_role_changed_meanwhile_removes_no_factor(array $change): void
    {
        Notification::fake();
        $member = $this->memberWithPasskey();
        Member::whereKey($this->admin->getKey())->update($change);

        $this->operate($member, 'remove-second-factor')->assertSessionHas('error', __('You are no longer an administrator'));
        $this->assertUnchanged($member);
        Notification::assertNothingSent();
    }

    public function test_an_administrator_who_lost_the_role_meanwhile_revokes_nobody(): void
    {
        $other = Member::factory()->administrator()->create();
        Member::whereKey($this->admin->getKey())->update(['admin_granted_at' => null]);

        $this->operate($other, 'revoke-administrator')->assertSessionHas('error', __('You are no longer an administrator'));
        $this->assertTrue($other->fresh()->isAdministrator());
    }

    /** @return array<string, array{string}> */
    public static function freshProofOperations(): array
    {
        return ['make administrator' => ['grant-administrator'], 'remove two-factor' => ['remove-second-factor']];
    }

    #[DataProvider('freshProofOperations')]
    public function test_a_stale_proof_changes_nothing_and_goes_to_the_entry_and_back_to_the_list(string $operation): void
    {
        $member = $this->memberWithPasskey();
        $this->get(self::LIST)->assertOk();
        $this->travel(15)->minutes();
        $this->travel(1)->seconds();

        $entry = route('member.admin_entry', ['again' => 1]);
        $this->operate($member, $operation)->assertRedirect($entry);
        $this->assertSame(url(self::LIST), session('url.intended'));
        $this->assertUnchanged($member);

        // From the page itself, whose visit the entry, a member page, answers by loading in full.
        $this->post("/admin/members/{$member->id}/{$operation}", [], self::VISIT)->assertStatus(409)->assertHeader('X-Inertia-Location', $entry);
        $this->assertUnchanged($member);
    }

    /** @return array<string, array{int|null, bool}> */
    public static function proofTimes(): array
    {
        return [
            'none, from before it was kept' => [null, false],
            'further ahead than the clock skew' => [61, false],
            'ahead within the clock skew' => [60, true],
            'at the end of the window' => [-15 * 60, true],
        ];
    }

    #[DataProvider('proofTimes')]
    public function test_only_a_proof_inside_the_window_lets_an_operation_through(?int $offset, bool $fresh): void
    {
        $key = AdminEntry::SESSION_KEY.'.proven_at';
        $offset === null ? session()->forget($key) : session()->put($key, now()->getTimestamp() + $offset);
        $member = $this->memberWithPasskey();

        foreach (['remove-second-factor', 'grant-administrator'] as $operation) {
            $fresh
                ? $this->operate($member, $operation)->assertSessionHas('status')
                : $this->operate($member, $operation)->assertRedirect(route('member.admin_entry', ['again' => 1]));
        }

        $this->assertSame($fresh, $member->fresh()->isAdministrator());
        $this->assertSame($fresh, $member->passkeys()->doesntExist());
    }

    /** What the page does before it opens a dialog the server would refuse to act on. */
    public function test_asking_for_a_proof_goes_to_the_entry_only_when_it_is_stale(): void
    {
        $this->get(self::LIST)->assertOk();
        $this->from(url(self::LIST))->post('/admin/members/proof')->assertRedirect(self::LIST);

        $this->travel(16)->minutes();
        $this->from(url(self::LIST))->post('/admin/members/proof')->assertRedirect(route('member.admin_entry', ['again' => 1]));
        $this->assertSame(url(self::LIST), session('url.intended'));
    }

    private function operate(Member $member, string $operation): TestResponse
    {
        session()->forget(['status', 'error']);

        return $this->from(url(self::LIST))->post("/admin/members/{$member->getKey()}/{$operation}");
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
