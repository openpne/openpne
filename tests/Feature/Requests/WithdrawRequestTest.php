<?php

namespace Tests\Feature\Requests;

use App\Features\Friend\Actions\CancelFriendRequest;
use App\Features\Friend\Actions\RejectFriendRequest;
use App\Features\Friend\Actions\SendFriendRequest;
use App\Features\Friend\Exceptions\FriendActionException;
use App\Features\Friend\Exceptions\FriendActionFailure;
use App\Features\Group\Actions\ApproveMember;
use App\Features\Group\Actions\CancelAdminTransfer;
use App\Features\Group\Actions\CancelGroupJoinRequest;
use App\Features\Group\Actions\DeclinePendingMember;
use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\Actions\RequestAdminTransfer;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Notifications\Group\AdminTransferRequestedNotification;
use App\Notifications\Group\GroupJoinRequestedNotification;
use App\Support\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Group\AssertsGroupFailure;
use Tests\TestCase;

class WithdrawRequestTest extends TestCase
{
    use AssertsGroupFailure;
    use RefreshDatabase;

    public function test_a_requester_withdraws_only_their_own_friend_request(): void
    {
        [$alice, $bob, $carol] = Member::factory()->count(3)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);
        app(SendFriendRequest::class)($carol, $bob);

        app(CancelFriendRequest::class)($alice, $bob);

        $this->assertFalse($bob->hasPendingRequestFrom($alice));
        $this->assertTrue($bob->hasPendingRequestFrom($carol));
        $this->assertFriendFails(FriendActionFailure::RequestNotFound, fn () => app(CancelFriendRequest::class)($alice, $bob));
        // The target cannot withdraw a request they received through this action.
        $this->assertFriendFails(FriendActionFailure::RequestNotFound, fn () => app(CancelFriendRequest::class)($bob, $carol));
        $this->assertTrue($bob->hasPendingRequestFrom($carol));
    }

    public function test_withdrawing_leaves_the_targets_notification_rows_unread(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);
        $this->assertSame(1, $bob->unreadNotifications()->count());

        app(CancelFriendRequest::class)($alice, $bob);

        $this->assertSame(1, $bob->unreadNotifications()->count());
    }

    public function test_an_admin_withdraws_the_pending_transfer_to_the_nominee_they_name(): void
    {
        [$group, $admin, $first, $second] = $this->groupWith('admin', 'member', 'member');
        app(RequestAdminTransfer::class)($admin, $group, $first);
        app(RequestAdminTransfer::class)($admin, $group, $second);

        // A stale screen still showing the first nominee must not withdraw the second.
        $this->assertFailsWith(GroupActionFailure::NotPending, fn () => app(CancelAdminTransfer::class)($admin, $group, $first));
        $this->assertSame($second->getKey(), $group->fresh()->pending_admin_member_id);

        app(CancelAdminTransfer::class)($admin, $group, $second);

        $this->assertNull($group->fresh()->pending_admin_member_id);
    }

    public function test_only_a_current_admin_withdraws_a_transfer(): void
    {
        [$group, $admin, $sub, $nominee] = $this->groupWith('admin', 'subAdmin', 'member');
        app(RequestAdminTransfer::class)($admin, $group, $nominee);

        $this->assertFailsWith(GroupActionFailure::NotAdmin, fn () => app(CancelAdminTransfer::class)($sub, $group, $nominee));
        $this->assertFailsWith(GroupActionFailure::NotAdmin, fn () => app(CancelAdminTransfer::class)($nominee, $group, $nominee));
        $this->assertSame($nominee->getKey(), $group->fresh()->pending_admin_member_id);

        // The successor of the admin who asked may withdraw it: the nomination is the group's.
        GroupMember::where('group_id', $group->getKey())->where('member_id', $admin->getKey())->update(['role' => GroupRole::Member]);
        GroupMember::where('group_id', $group->getKey())->where('member_id', $sub->getKey())->update(['role' => GroupRole::Admin]);

        $this->assertFailsWith(GroupActionFailure::NotAdmin, fn () => app(CancelAdminTransfer::class)($admin, $group, $nominee));
        app(CancelAdminTransfer::class)($sub, $group, $nominee);
        $this->assertNull($group->fresh()->pending_admin_member_id);
    }

    public function test_friend_requests_to_one_member_stop_at_the_daily_limit(): void
    {
        [$alice, $bob, $carol] = Member::factory()->count(3)->create()->all();

        foreach (range(1, 3) as $_) {
            app(SendFriendRequest::class)($alice, $bob);
            app(CancelFriendRequest::class)($alice, $bob);
        }

        $this->assertFriendFails(FriendActionFailure::TooManyRequests, fn () => app(SendFriendRequest::class)($alice, $bob));
        $this->assertFalse($bob->hasPendingRequestFrom($alice));
        // Another target has its own count.
        app(SendFriendRequest::class)($alice, $carol);
        $this->assertTrue($carol->hasPendingRequestFrom($alice));
    }

    public function test_refused_friend_requests_spend_no_attempt_but_rejected_ones_do(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);
        $this->assertFriendFails(FriendActionFailure::DuplicateRequest, fn () => app(SendFriendRequest::class)($alice, $bob));
        $this->assertFriendFails(FriendActionFailure::DuplicateRequest, fn () => app(SendFriendRequest::class)($alice, $bob));
        app(RejectFriendRequest::class)($bob, $alice);

        app(SendFriendRequest::class)($alice, $bob);
        app(CancelFriendRequest::class)($alice, $bob);
        app(SendFriendRequest::class)($alice, $bob);
        app(CancelFriendRequest::class)($alice, $bob);

        $this->assertFriendFails(FriendActionFailure::TooManyRequests, fn () => app(SendFriendRequest::class)($alice, $bob));
    }

    public function test_a_zero_limit_switches_the_count_off(): void
    {
        config(['openpne.throttle.request_repeat' => 0]);
        [$alice, $bob] = Member::factory()->count(2)->create()->all();

        foreach (range(1, 5) as $_) {
            app(SendFriendRequest::class)($alice, $bob);
            app(CancelFriendRequest::class)($alice, $bob);
        }

        app(SendFriendRequest::class)($alice, $bob);
        $this->assertTrue($bob->hasPendingRequestFrom($alice));
    }

    public function test_join_requests_to_one_group_stop_at_the_daily_limit(): void
    {
        $member = Member::factory()->create();
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);
        $open = Group::factory()->create(['register_policy' => JoinPolicy::Open]);

        app(JoinGroup::class)($member, $group);
        $this->assertFailsWith(GroupActionFailure::AlreadyRequested, fn () => app(JoinGroup::class)($member, $group));
        app(CancelGroupJoinRequest::class)($member, $group);
        app(JoinGroup::class)($member, $group);
        app(CancelGroupJoinRequest::class)($member, $group);
        app(JoinGroup::class)($member, $group);
        app(CancelGroupJoinRequest::class)($member, $group);

        $this->assertFailsWith(GroupActionFailure::TooManyRequests, fn () => app(JoinGroup::class)($member, $group));
        $this->assertFalse(GroupMembership::isPending($group, $member));

        // Joining an open group is not a request and is not counted.
        foreach (range(1, 4) as $_) {
            app(JoinGroup::class)($member, $open);
            GroupMember::where('group_id', $open->getKey())->where('member_id', $member->getKey())->delete();
        }
        $this->addToAssertionCount(1);
    }

    public function test_the_refusal_carries_the_seconds_until_an_attempt_frees_up(): void
    {
        $this->freezeTime();
        config(['openpne.throttle.request_repeat' => 1]);
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);
        app(CancelFriendRequest::class)($alice, $bob);
        $this->travel(2)->hours();

        try {
            app(SendFriendRequest::class)($alice, $bob);
            $this->fail('expected FriendActionException');
        } catch (FriendActionException $e) {
            $this->assertSame(FriendActionFailure::TooManyRequests, $e->reason);
            $this->assertSame(22 * 3600, $e->retryAfter);
        }
    }

    public function test_joining_reads_the_policy_and_membership_under_the_lock(): void
    {
        $member = Member::factory()->create();
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);
        $stale = Group::findOrFail($group->getKey());
        $group->forceFill(['register_policy' => JoinPolicy::Open])->save();

        $this->assertFalse(app(JoinGroup::class)($member, $stale));
        $this->assertTrue(GroupMembership::isMember($group, $member));
        $this->assertFalse(GroupMembership::isPending($group, $member));

        $other = Member::factory()->create();
        $staleOpen = Group::findOrFail($group->getKey());
        $group->forceFill(['register_policy' => JoinPolicy::Approval])->save();
        $this->assertTrue(app(JoinGroup::class)($other, $staleOpen));
        $this->assertTrue(GroupMembership::isPending($group, $other));
    }

    public function test_an_approved_applicant_resubmitting_spends_no_attempt(): void
    {
        config(['openpne.throttle.request_repeat' => 1]);
        [$group, $admin] = $this->groupWith('admin');
        $group->forceFill(['register_policy' => JoinPolicy::Approval])->save();
        $applicant = Member::factory()->create();
        app(JoinGroup::class)($applicant, $group);
        app(ApproveMember::class)($admin, $group, $applicant);

        $this->assertFailsWith(GroupActionFailure::AlreadyMember, fn () => app(JoinGroup::class)($applicant, $group));
        $this->assertFalse(GroupMembership::isPending($group, $applicant));
    }

    public function test_transfer_requests_count_per_group_and_nominee(): void
    {
        [$group, $admin, $first, $second] = $this->groupWith('admin', 'member', 'member');

        foreach (range(1, 3) as $_) {
            app(RequestAdminTransfer::class)($admin, $group, $first);
            app(CancelAdminTransfer::class)($admin, $group, $first);
        }

        $this->assertFailsWith(GroupActionFailure::TooManyRequests, fn () => app(RequestAdminTransfer::class)($admin, $group, $first));
        $this->assertNull($group->fresh()->pending_admin_member_id);
        app(RequestAdminTransfer::class)($admin, $group, $second);
        $this->assertSame($second->getKey(), $group->fresh()->pending_admin_member_id);

        [$otherGroup] = $this->groupWith();
        foreach ([[$admin, GroupRole::Admin], [$first, GroupRole::Member]] as [$who, $role]) {
            GroupMember::forceCreate(['group_id' => $otherGroup->getKey(), 'member_id' => $who->getKey(), 'role' => $role]);
        }
        app(RequestAdminTransfer::class)($admin, $otherGroup, $first);
        $this->assertSame($first->getKey(), $otherGroup->fresh()->pending_admin_member_id);

        app(CancelAdminTransfer::class)($admin, $group, $second);
        $group->members()->where('member_id', $second->getKey())->update(['role' => GroupRole::Admin->value]);
        app(RequestAdminTransfer::class)($second, $group, $first);
        $this->assertSame($first->getKey(), $group->fresh()->pending_admin_member_id);
    }

    public function test_a_request_refused_for_a_block_spends_no_attempt(): void
    {
        config(['openpne.throttle.request_repeat' => 1]);
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        DB::table('member_blocks')->insert(['blocker_id' => $bob->getKey(), 'blocked_id' => $alice->getKey(), 'created_at' => now()]);

        try {
            app(SendFriendRequest::class)($alice, $bob);
            $this->fail('expected FriendActionException');
        } catch (FriendActionException $e) {
            $this->assertSame(FriendActionFailure::Blocked, $e->reason);
        }
        DB::table('member_blocks')->delete();
        app(SendFriendRequest::class)($alice, $bob);
        $this->assertTrue($bob->hasPendingRequestFrom($alice));
    }

    public function test_a_withdrawn_friend_request_sends_no_queued_notice(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);
        $notice = new FriendRequestedNotification($alice);
        $this->assertTrue($notice->shouldSend($bob, 'database'));

        app(CancelFriendRequest::class)($alice, $bob);
        $this->assertFalse($notice->shouldSend($bob, 'database'));
        $this->assertFalse($notice->shouldSend($bob, 'mail'));

        // Delivered through the queue path as well: no row is written.
        $bob->notify(new FriendRequestedNotification($alice));
        $this->assertSame(1, $bob->notifications()->count());
    }

    public function test_the_friend_notice_keeps_its_feature_gate(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);
        $this->setSnsSetting(Feature::Friend->settingKey(), false);

        $this->assertFalse((new FriendRequestedNotification($alice))->shouldSend($bob, 'database'));
    }

    public function test_the_group_notices_keep_their_feature_gate(): void
    {
        [$group, $admin, $nominee] = $this->groupWith('admin', 'member');
        $group->forceFill(['register_policy' => JoinPolicy::Approval])->save();
        $applicant = Member::factory()->create();
        app(JoinGroup::class)($applicant, $group);
        app(RequestAdminTransfer::class)($admin, $group, $nominee);
        $this->setSnsSetting(Feature::Group->settingKey(), false);

        $this->assertFalse((new GroupJoinRequestedNotification($group, $applicant))->shouldSend($admin, 'database'));
        $this->assertFalse((new AdminTransferRequestedNotification($group->fresh(), $admin))->shouldSend($nominee, 'database'));
    }

    public function test_a_join_notice_goes_only_to_a_current_admin_of_a_pending_request(): void
    {
        [$group, $admin, $other] = $this->groupWith('admin', 'admin');
        $group->forceFill(['register_policy' => JoinPolicy::Approval])->save();
        $applicant = Member::factory()->create();
        app(JoinGroup::class)($applicant, $group);
        $notice = new GroupJoinRequestedNotification($group, $applicant);

        $this->assertTrue($notice->shouldSend($admin, 'database'));
        $this->assertTrue($notice->shouldSend($other, 'mail'));

        GroupMember::where('group_id', $group->getKey())->where('member_id', $other->getKey())->update(['role' => GroupRole::Member]);
        $this->assertFalse($notice->shouldSend($other, 'mail'));

        DB::table('member_blocks')->insert(['blocker_id' => $admin->getKey(), 'blocked_id' => $applicant->getKey(), 'created_at' => now()]);
        $this->assertFalse($notice->shouldSend($admin, 'database'));
        DB::table('member_blocks')->delete();

        app(CancelGroupJoinRequest::class)($applicant, $group);
        $this->assertFalse($notice->shouldSend($admin, 'database'));
    }

    public function test_an_answered_join_request_sends_no_queued_notice(): void
    {
        [$group, $admin] = $this->groupWith('admin');
        $group->forceFill(['register_policy' => JoinPolicy::Approval])->save();
        [$approved, $declined] = Member::factory()->count(2)->create()->all();
        app(JoinGroup::class)($approved, $group);
        app(JoinGroup::class)($declined, $group);

        app(ApproveMember::class)($admin, $group, $approved);
        app(DeclinePendingMember::class)($admin, $group, $declined);

        $this->assertFalse((new GroupJoinRequestedNotification($group, $approved))->shouldSend($admin, 'database'));
        $this->assertFalse((new GroupJoinRequestedNotification($group, $declined))->shouldSend($admin, 'database'));
    }

    public function test_a_transfer_notice_goes_only_to_the_current_nominee(): void
    {
        [$group, $admin, $first, $second] = $this->groupWith('admin', 'member', 'member');
        app(RequestAdminTransfer::class)($admin, $group, $first);
        $toFirst = new AdminTransferRequestedNotification($group, $admin);
        $this->assertTrue($toFirst->shouldSend($first, 'database'));

        app(RequestAdminTransfer::class)($admin, $group, $second);
        $this->assertFalse($toFirst->shouldSend($first, 'database'));
        $this->assertTrue($toFirst->shouldSend($second, 'database'));

        app(CancelAdminTransfer::class)($admin, $group, $second);
        $this->assertFalse($toFirst->shouldSend($second, 'database'));
    }

    private function assertFriendFails(FriendActionFailure $expected, callable $run): void
    {
        try {
            $run();
            $this->fail('expected FriendActionException');
        } catch (FriendActionException $e) {
            $this->assertSame($expected, $e->reason);
        }
    }

    /** @return array{0: Group, 1?: Member, 2?: Member, 3?: Member} */
    private function groupWith(string ...$roles): array
    {
        $group = Group::factory()->create();
        $out = [$group];

        foreach ($roles as $role) {
            $member = Member::factory()->create();
            GroupMember::factory()->{$role}()->create([
                'group_id' => $group->getKey(),
                'member_id' => $member->getKey(),
            ]);
            $out[] = $member;
        }

        return $out;
    }
}
