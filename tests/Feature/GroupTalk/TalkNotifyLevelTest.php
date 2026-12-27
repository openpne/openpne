<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTopic\TopicReadAccess;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use Illuminate\Support\Facades\DB;

class TalkNotifyLevelTest extends TalkTestCase
{
    public function test_a_member_chooses_each_level_and_goes_back_to_the_settings(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);

        foreach (['all', 'mentions', 'mentions', 'none', null] as $level) {
            $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk/notify", ['level' => $level])->assertNoContent();
            $this->assertDatabaseHas('group_members', ['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'talk_notify_level' => $level]);
        }
    }

    public function test_a_choice_is_for_one_member_in_one_group(): void
    {
        $group = $this->group();
        $other = $this->group();
        $member = $this->memberOf($group);
        $neighbour = $this->memberOf($group);
        GroupMember::factory()->create(['group_id' => $other->getKey(), 'member_id' => $member->getKey()]);

        $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk/notify", ['level' => 'none'])->assertNoContent();

        $this->assertDatabaseHas('group_members', ['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'talk_notify_level' => 'none']);
        $this->assertDatabaseHas('group_members', ['group_id' => $group->getKey(), 'member_id' => $neighbour->getKey(), 'talk_notify_level' => null]);
        $this->assertDatabaseHas('group_members', ['group_id' => $other->getKey(), 'member_id' => $member->getKey(), 'talk_notify_level' => null]);
    }

    public function test_a_non_member_reader_cannot_choose(): void
    {
        $group = $this->group(TopicReadAccess::Everyone);
        $outsider = Member::factory()->create();

        $this->actingAs($outsider)->get("/groups/{$group->getKey()}/talk")->assertOk();
        $this->actingAs($outsider)
            ->postJson("/groups/{$group->getKey()}/talk/notify", ['level' => 'mentions'])
            ->assertNotFound();
    }

    public function test_a_missing_or_unknown_level_is_a_validation_error(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);

        foreach ([[], ['level' => 'loud'], ['level' => ['all']]] as $body) {
            $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk/notify", $body)->assertJsonValidationErrorFor('level');
        }
    }

    public function test_the_talk_page_carries_the_membership_and_the_choice(): void
    {
        $group = $this->group(TopicReadAccess::Everyone);
        $member = $this->memberOf($group);

        $this->actingAs($member)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page->where('isMember', true)->where('notifyLevel', null)->where('newMessagesNotified', false));

        $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk/notify", ['level' => 'mentions']);

        $this->actingAs($member)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page->where('notifyLevel', 'mentions'));

        $member->setNotificationSetting(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail, true);
        $this->actingAs($member->fresh())->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page->where('newMessagesNotified', true));

        // A reader who is not a member is offered neither control.
        $reader = Member::factory()->create();
        $this->actingAs($reader)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page->where('isMember', false)->where('notifyLevel', null)->where('joinPending', false));

        DB::table('group_join_requests')->insert(['group_id' => $group->getKey(), 'member_id' => $reader->getKey(), 'created_at' => now()]);
        $this->actingAs($reader)->get("/groups/{$group->getKey()}/talk")
            ->assertInertia(fn ($page) => $page->where('joinPending', true));
    }

    public function test_leaving_clears_the_choice(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $this->actingAs($member)->postJson("/groups/{$group->getKey()}/talk/notify", ['level' => 'mentions']);

        $this->actingAs($member)->post("/groups/{$group->getKey()}/quit")->assertRedirect();

        $this->assertDatabaseMissing('group_members', [
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
        ]);
    }
}
