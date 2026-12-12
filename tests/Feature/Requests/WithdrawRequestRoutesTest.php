<?php

namespace Tests\Feature\Requests;

use App\Features\Friend\Actions\SendFriendRequest;
use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\LocalizedDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WithdrawRequestRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_classic_sent_requests_offer_a_withdraw_form_that_withdraws(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);

        $this->actingAs($alice)->get('/friend/requests')
            ->assertOk()
            ->assertSee('action="'.route('friend.cancel').'"', false)
            ->assertSee('name="target_id" value="'.$bob->getKey().'"', false);

        $this->actingAs($alice)->post('/friend/cancel', ['target_id' => $bob->getKey()])
            ->assertRedirect(route('friend.requests'))
            ->assertSessionHas('status');
        $this->assertFalse($bob->hasPendingRequestFrom($alice));

        $this->actingAs($alice)->post('/friend/cancel', ['target_id' => $bob->getKey()])
            ->assertSessionHas('error');
    }

    public function test_the_received_side_offers_no_withdraw_form(): void
    {
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);

        $this->actingAs($bob)->get('/friend/requests')
            ->assertOk()
            ->assertDontSee('action="'.route('friend.cancel').'"', false);
    }

    public function test_modern_sent_requests_reach_the_same_endpoint(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        app(SendFriendRequest::class)($alice, $bob);

        $this->actingAs($alice)->get('/friend/requests')
            ->assertInertia(fn ($page) => $page->component('friend/requests')->where('sent.data.0.id', $bob->getKey()));

        $this->actingAs($alice)->post('/friend/cancel', ['target_id' => $bob->getKey()])
            ->assertRedirect(route('friend.requests'));
        $this->assertFalse($bob->hasPendingRequestFrom($alice));
    }

    public function test_the_limit_reaches_the_member_with_when_to_try_again(): void
    {
        $this->freezeTime();
        config(['openpne.throttle.request_repeat' => 1]);
        [$alice, $bob] = Member::factory()->count(2)->create()->all();
        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey()]);
        $this->actingAs($alice)->post('/friend/cancel', ['target_id' => $bob->getKey()]);

        $this->actingAs($alice)->post('/friend/link', ['target_id' => $bob->getKey()])
            ->assertSessionHas('error', __('You can send this member up to :max %friend% requests in 24 hours. You can send one again after :time.', [
                'max' => 1,
                'time' => LocalizedDate::dateTime(now()->addDay()),
            ]));
        $this->assertFalse($bob->hasPendingRequestFrom($alice));
    }

    public function test_the_group_limits_reach_the_member_with_when_to_try_again(): void
    {
        $this->freezeTime();
        config(['openpne.throttle.request_repeat' => 1]);
        $member = Member::factory()->create();
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);
        $this->actingAs($member)->post("/groups/{$group->getKey()}/join");
        $time = LocalizedDate::dateTime(now()->addDay());
        $this->actingAs($member)->post("/groups/{$group->getKey()}/join/cancel");

        $this->actingAs($member)->post("/groups/{$group->getKey()}/join")
            ->assertSessionHas('error', __('You can send this %community% up to :max join requests in 24 hours. You can send one again after :time.', ['max' => 1, 'time' => $time]));

        $admin = $this->join($group, GroupRole::Admin);
        $nominee = $this->join($group, GroupRole::Member);
        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer", ['member_id' => $nominee->getKey()]);
        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer/cancel", ['member_id' => $nominee->getKey()]);

        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer", ['member_id' => $nominee->getKey()])
            ->assertSessionHas('error', __('You can ask this member to take over up to :max times in 24 hours. You can ask again after :time.', ['max' => 1, 'time' => $time]));
    }

    public function test_the_join_status_follows_what_happened_not_the_policy_on_screen(): void
    {
        $member = Member::factory()->create();
        $open = Group::factory()->create(['register_policy' => JoinPolicy::Open]);
        $approval = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);

        $this->actingAs($member)->post("/groups/{$open->getKey()}/join")
            ->assertSessionHas('status', __('You have joined this %community%.'));
        $this->actingAs($member)->post("/groups/{$approval->getKey()}/join")
            ->assertSessionHas('status', __('Your join request has been sent.'));
    }

    public function test_classic_pending_notice_offers_a_withdraw_form_that_withdraws(): void
    {
        $member = Member::factory()->create();
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);
        app(JoinGroup::class)($member, $group);

        $this->actingAs($member)->get("/groups/{$group->getKey()}")
            ->assertOk()
            ->assertSee('action="'.route('group.join.cancel', $group).'"', false);

        $this->actingAs($member)->post("/groups/{$group->getKey()}/join/cancel")
            ->assertRedirect(route('group.show', $group))
            ->assertSessionHas('status', __('Join request cancelled.'));
        $this->assertFalse(GroupMembership::isPending($group, $member));

        $this->actingAs($member)->get("/groups/{$group->getKey()}")
            ->assertDontSee('action="'.route('group.join.cancel', $group).'"', false);
        $this->actingAs($member)->post("/groups/{$group->getKey()}/join/cancel")
            ->assertSessionHas('error', __('No pending request found.'));
    }

    public function test_modern_group_home_carries_the_pending_state(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Approval]);
        app(JoinGroup::class)($member, $group);

        $this->actingAs($member)->get("/groups/{$group->getKey()}")
            ->assertInertia(fn ($page) => $page->component('group/show')->where('isPending', true));
        $this->actingAs($member)->post("/groups/{$group->getKey()}/join/cancel")
            ->assertRedirect(route('group.show', $group));
        $this->assertFalse(GroupMembership::isPending($group, $member));
    }

    public function test_classic_roster_offers_the_admin_a_transfer_withdraw_form(): void
    {
        $group = Group::factory()->create();
        $admin = $this->join($group, GroupRole::Admin);
        $sub = $this->join($group, GroupRole::SubAdmin);
        $nominee = $this->join($group, GroupRole::Member);
        $group->forceFill(['pending_admin_member_id' => $nominee->getKey()])->save();
        $action = 'action="'.route('group.members.transfer.cancel', $group).'"';

        $this->actingAs($admin)->get("/groups/{$group->getKey()}/members/manage")
            ->assertOk()->assertSee($action, false)
            ->assertSee('name="member_id" value="'.$nominee->getKey().'"', false);
        $this->actingAs($sub)->get("/groups/{$group->getKey()}/members/manage")
            ->assertOk()->assertDontSee($action, false);

        $this->actingAs($sub)->post("/groups/{$group->getKey()}/members/transfer/cancel", ['member_id' => $nominee->getKey()])
            ->assertNotFound();
        $this->assertSame($nominee->getKey(), $group->fresh()->pending_admin_member_id);

        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer/cancel", ['member_id' => $nominee->getKey()])
            ->assertRedirect(route('group.members.manage', ['group' => $group->getKey()]))
            ->assertSessionHas('status', __('Admin transfer request cancelled.'));
        $this->assertNull($group->fresh()->pending_admin_member_id);

        $this->actingAs($admin)->post("/groups/{$group->getKey()}/members/transfer/cancel", ['member_id' => $nominee->getKey()])
            ->assertSessionHas('error', __('That admin transfer request is no longer pending.'));
    }

    private function join(Group $group, GroupRole $role): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'role' => $role,
        ]);

        return $member;
    }
}
