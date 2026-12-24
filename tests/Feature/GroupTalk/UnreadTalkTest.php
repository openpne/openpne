<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\Queries\CountGroupsWithUnreadTalk;
use App\Features\GroupTalk\Queries\JoinedTalkRooms;
use App\Features\GroupTalk\Queries\TalkUnreadSnapshot;
use App\Features\Home\UnreadCounts;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\DB;

class UnreadTalkTest extends TalkTestCase
{
    /**
     * The room list's rows, each checked against the group page's own count.
     *
     * @return array<int, array{count: int, muted: bool}> keyed by group id
     */
    private function countsFor(Member $viewer): array
    {
        $counts = [];
        foreach (app(JoinedTalkRooms::class)($viewer)->items() as $room) {
            $counts[$room->group->getKey()] = ['count' => $room->unread, 'muted' => $room->muted];
            $this->assertSame($room->unread, app(TalkUnreadSnapshot::class)($room->group, $viewer)['count']);
        }

        return $counts;
    }

    private function navCount(Member $viewer): int
    {
        return app(CountGroupsWithUnreadTalk::class)($viewer);
    }

    public function test_another_member_s_message_is_unread(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->count(2)->create([
            'group_id' => $group->getKey(),
            'member_id' => $this->memberOf($group)->getKey(),
        ]);

        $this->assertSame(2, $this->countsFor($viewer)[$group->getKey()]['count']);
        $this->assertSame(1, $this->navCount($viewer));
    }

    public function test_your_own_messages_are_never_unread(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->count(3)->create([
            'group_id' => $group->getKey(),
            'member_id' => $viewer->getKey(),
        ]);

        $this->assertSame(0, $this->countsFor($viewer)[$group->getKey()]['count']);
        $this->assertSame(0, $this->navCount($viewer));
    }

    public function test_a_withdrawn_author_s_message_still_counts_as_unread(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->withdrawnAuthor()->create(['group_id' => $group->getKey()]);

        $this->assertSame(1, $this->countsFor($viewer)[$group->getKey()]['count']);
        $this->assertSame(1, $this->navCount($viewer));
    }

    public function test_messages_at_or_before_the_cursor_are_read(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        $messages = GroupMessage::factory()->count(3)->create([
            'group_id' => $group->getKey(),
            'member_id' => $this->memberOf($group)->getKey(),
        ]);

        $this->actingAs($viewer)
            ->postJson("/groups/{$group->getKey()}/talk/read", ['messageId' => $messages[1]->getKey()])
            ->assertNoContent();

        $this->assertSame(1, $this->countsFor($viewer)[$group->getKey()]['count']);
    }

    public function test_deleting_the_message_the_cursor_names_leaves_the_count_alone(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        $other = $this->memberOf($group);
        $messages = GroupMessage::factory()->count(3)->create([
            'group_id' => $group->getKey(),
            'member_id' => $other->getKey(),
        ]);

        $this->actingAs($viewer)
            ->postJson("/groups/{$group->getKey()}/talk/read", ['messageId' => $messages[1]->getKey()])
            ->assertNoContent();
        $messages[1]->delete();

        $this->assertSame(1, $this->countsFor($viewer)[$group->getKey()]['count'], 'only the surviving newer message is unread');
    }

    public function test_a_non_member_has_no_row_and_so_no_unread(): void
    {
        $group = $this->group();
        GroupMessage::factory()->create(['group_id' => $group->getKey()]);
        $outsider = Member::factory()->create();

        $this->assertSame([], $this->countsFor($outsider));
        $this->assertSame(0, $this->navCount($outsider));
    }

    public function test_muting_drops_a_group_from_the_nav_badge_but_keeps_its_own_count(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->count(2)->create([
            'group_id' => $group->getKey(),
            'member_id' => $this->memberOf($group)->getKey(),
        ]);

        $this->actingAs($viewer)
            ->postJson("/groups/{$group->getKey()}/talk/notify", ['level' => 'mentions'])
            ->assertNoContent();

        $this->assertSame(0, $this->navCount($viewer), 'a muted group is not what the nav badge is for');
        $counts = $this->countsFor($viewer);
        $this->assertSame(2, $counts[$group->getKey()]['count']);
        $this->assertTrue($counts[$group->getKey()]['muted']);
    }

    public function test_the_nav_badge_counts_groups_not_messages(): void
    {
        $viewer = Member::factory()->create();
        foreach (range(1, 2) as $i) {
            $group = $this->group();
            DB::table('group_members')->insert([
                'group_id' => $group->getKey(), 'member_id' => $viewer->getKey(), 'role' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            GroupMessage::factory()->count(4)->create([
                'group_id' => $group->getKey(),
                'member_id' => $this->memberOf($group)->getKey(),
            ]);
        }

        $this->assertSame(2, $this->navCount($viewer), 'two rooms with something new, not eight messages');
    }

    public function test_one_group_s_messages_never_count_toward_another(): void
    {
        $group = $this->group();
        $elsewhere = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->count(2)->create(['group_id' => $elsewhere->getKey()]);

        $this->assertSame(0, $this->countsFor($viewer)[$group->getKey()]['count']);
        $this->assertSame(0, $this->navCount($viewer));
    }

    /** The badge reads each group's newest message by someone else, not the group's newest. */
    public function test_your_own_newer_message_does_not_hide_an_unread_one(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $this->memberOf($group)->getKey(),
        ]);
        GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);

        $this->assertSame(1, $this->countsFor($viewer)[$group->getKey()]['count']);
        $this->assertSame(1, $this->navCount($viewer));
    }

    public function test_a_message_is_told_apart_from_the_cursor_in_its_own_second_by_id(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        $at = now()->addMinute()->startOfSecond();
        $messages = GroupMessage::factory()->count(2)->create([
            'group_id' => $group->getKey(),
            'member_id' => $this->memberOf($group)->getKey(),
            'created_at' => $at,
        ]);
        $readTo = fn (GroupMessage $message) => DB::table('group_members')
            ->where('group_id', $group->getKey())->where('member_id', $viewer->getKey())
            ->update(['talk_read_at' => $at, 'talk_read_message_id' => $message->getKey()]);

        $readTo($messages[0]);
        $this->assertSame(1, $this->countsFor($viewer)[$group->getKey()]['count']);
        $this->assertSame(1, $this->navCount($viewer));

        $readTo($messages[1]);
        $this->assertSame(0, $this->countsFor($viewer)[$group->getKey()]['count']);
        $this->assertSame(0, $this->navCount($viewer));
    }

    /** Migrated times are stored unconverted, so a cursor can name a time the site's zone skips. */
    public function test_a_cursor_inside_a_daylight_saving_gap_counts_from_the_time_it_stores(): void
    {
        $zone = date_default_timezone_get();
        config(['app.timezone' => 'America/New_York']);
        date_default_timezone_set('America/New_York');

        try {
            $group = $this->group();
            $viewer = $this->memberOf($group);
            foreach (['02:10:00', '02:40:00', '03:05:00'] as $time) {
                DB::table('group_messages')->where('id', GroupMessage::factory()->create(['group_id' => $group->getKey()])->getKey())
                    ->update(['created_at' => "2026-03-08 {$time}"]);
            }
            DB::table('group_members')->where('member_id', $viewer->getKey())->update(['talk_read_at' => '2026-03-08 02:20:00', 'talk_read_message_id' => 0]);

            $this->assertSame(2, $this->countsFor($viewer)[$group->getKey()]['count']);
            $this->assertSame(1, $this->navCount($viewer));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function test_each_room_is_counted_from_its_own_cursor(): void
    {
        $viewer = Member::factory()->create();
        $expected = [];
        foreach ([3, 1, 0, 2] as $unread) {
            $group = $this->group();
            $messages = GroupMessage::factory()->count(3)->create(['group_id' => $group->getKey()]);
            $read = 3 - $unread;
            GroupMember::factory()->create([
                'group_id' => $group->getKey(),
                'member_id' => $viewer->getKey(),
                'talk_read_at' => $messages[max($read - 1, 0)]->created_at,
                'talk_read_message_id' => $read === 0 ? 0 : $messages[$read - 1]->getKey(),
            ]);
            $expected[$group->getKey()] = $unread;
        }

        $counts = $this->countsFor($viewer);
        foreach ($expected as $groupId => $unread) {
            $this->assertSame($unread, $counts[$groupId]['count']);
        }
        $this->assertSame(3, $this->navCount($viewer));
    }

    public function test_the_shared_badge_reports_zero_while_the_unit_is_off(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->create(['group_id' => $group->getKey()]);
        $this->assertSame(1, app(UnreadCounts::class)->for($viewer)['groupTalks']);

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->freshRequestState();

        $this->assertSame(0, app(UnreadCounts::class)->for($viewer)['groupTalks']);
    }

    public function test_the_shared_props_and_endpoint_carry_the_count(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->create(['group_id' => $group->getKey()]);

        $this->actingAs($viewer)->getJson('/unread-counts')->assertJsonPath('unread.groupTalks', 1);
        $this->actingAs($viewer)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('unread.groupTalks', 1));
    }

    public function test_the_room_list_carries_each_group_s_own_count(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        GroupMessage::factory()->count(2)->create([
            'group_id' => $group->getKey(),
            'member_id' => $this->memberOf($group)->getKey(),
        ]);

        $this->actingAs($viewer)->get('/groups/mine')
            ->assertInertia(fn ($page) => $page
                ->where('rooms.data.0.id', $group->getKey())
                ->where('rooms.data.0.unread', 2)
                ->where('rooms.data.0.muted', false));
    }

    public function test_someone_else_s_group_list_carries_no_unread(): void
    {
        $group = $this->group();
        $owner = $this->memberOf($group);
        $viewer = Member::factory()->create();
        GroupMessage::factory()->create(['group_id' => $group->getKey()]);

        $this->actingAs($viewer)->get("/groups/mine?id={$owner->getKey()}")
            ->assertInertia(fn ($page) => $page->where('view', 'grid')->where('isOwner', false)->missing('talkUnread'));
    }
}
