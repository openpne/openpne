<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListDiariesTool;
use App\Mcp\Tools\ListTopicsTool;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\MemberImage;
use App\Support\Stream\SettledFeed;
use App\Support\Visibility;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

class ListAfterPositionTest extends McpTestCase
{
    private Member $viewer;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewer = Member::factory()->create();
        $this->author = Member::factory()->create();
        Sanctum::actingAs($this->viewer, [McpAbilities::READ]);
    }

    private function diary(array $attributes = [], Visibility $visibility = Visibility::Members, ?Member $author = null): Diary
    {
        return Diary::factory()->create([
            'member_id' => ($author ?? $this->author)->getKey(),
            'visibility' => $visibility,
            'created_at' => now()->subMinute(),
            ...$attributes,
        ]);
    }

    /** An id nobody can read, as one of a diary still being saved is. */
    private function beingSaved(): void
    {
        DB::table('diaries')->where('id', $this->diary()->getKey())->delete();
    }

    private function young(): array
    {
        return ['created_at' => now()->subSeconds(SettledFeed::SETTLE_SECONDS - 5)];
    }

    private function topic(Group $group, array $attributes = [], ?Member $author = null): GroupTopic
    {
        return GroupTopic::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => ($author ?? $this->author)->getKey(),
            'created_at' => now()->subMinute(),
            ...$attributes,
        ]);
    }

    private function join(Group $group): Group
    {
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $this->viewer->getKey()]);

        return $group;
    }

    private function structured(string $tool, array $arguments = []): array
    {
        OpenPneServer::tool($tool, $arguments)
            ->assertOk()
            ->assertStructuredContent(function ($json) use (&$content) {
                $content = $json->toArray();
                $json->etc();
            });

        return $content;
    }

    /** @return list<int> */
    private function diaries(array $arguments = [], ?array &$content = null): array
    {
        $content = $this->structured(ListDiariesTool::class, $arguments);

        return array_column($content['diaries'], 'diaryId');
    }

    /** @return list<int> */
    private function topics(array $arguments = [], ?array &$content = null): array
    {
        $content = $this->structured(ListTopicsTool::class, $arguments);

        return array_column($content['topics'], 'topicId');
    }

    public function test_diaries_after_a_position_come_by_id_with_the_position_to_hand_back(): void
    {
        $first = $this->diary(['created_at' => now()->subMinutes(3)]);
        $second = $this->diary(['created_at' => now()->subMinutes(1)]);
        $third = $this->diary(['created_at' => now()->subMinutes(2)]);

        $this->assertSame([$second->getKey(), $third->getKey()], $this->diaries(['after_diary_id' => $first->getKey()], $content));
        $this->assertSame(['hasOlder' => false, 'olderCursor' => null, 'afterDiaryId' => $third->getKey(), 'hasNewer' => false], array_diff_key($content, ['diaries' => 0]));

        $this->assertSame([], $this->diaries(['after_diary_id' => $third->getKey()], $content));
        $this->assertSame($third->getKey(), $content['afterDiaryId']);
        $this->assertSame([$first->getKey(), $second->getKey(), $third->getKey()], $this->diaries(['after_diary_id' => 0]));

        $this->assertSame([], $this->diaries(['after_diary_id' => $third->getKey() + 1000], $content));
        $this->assertSame($third->getKey() + 1000, $content['afterDiaryId']);
        OpenPneServer::tool(ListDiariesTool::class, ['after_diary_id' => -1])->assertHasErrors(['after diary id']);
    }

    public function test_a_removed_diarys_id_still_works_as_a_position(): void
    {
        $this->diary();
        $gone = $this->diary();
        $next = $this->diary();
        DB::table('diaries')->where('id', $gone->getKey())->delete();

        $this->assertSame([$next->getKey()], $this->diaries(['after_diary_id' => $gone->getKey()]));
    }

    public function test_newer_is_reported_only_for_a_settled_diary_past_the_answer(): void
    {
        $diaries = Diary::factory()->count(SettledFeed::SIZE)->create(['member_id' => $this->author->getKey(), 'created_at' => now()->subMinute()]);

        $this->assertCount(SettledFeed::SIZE, $this->diaries(['after_diary_id' => 0], $content));
        $this->assertFalse($content['hasNewer']);

        $this->beingSaved();
        $young = $this->diary($this->young());
        $this->diaries(['after_diary_id' => 0], $content);
        $this->assertFalse($content['hasNewer']);
        $this->assertSame($diaries->last()->getKey(), $content['afterDiaryId']);

        $young->forceFill(['created_at' => now()->subMinute()])->save();
        $this->diaries(['after_diary_id' => 0], $content);
        $this->assertTrue($content['hasNewer']);
        $this->assertSame([$young->getKey()], $this->diaries(['after_diary_id' => $content['afterDiaryId']]));
    }

    public function test_an_answer_stops_before_the_first_unsettled_diary(): void
    {
        $before = $this->diary();
        $this->beingSaved();
        $young = $this->diary($this->young());
        $after = $this->diary();

        $this->assertSame([$before->getKey()], $this->diaries(['after_diary_id' => 0]));
        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();
        $this->assertSame([$young->getKey(), $after->getKey()], $this->diaries(['after_diary_id' => $before->getKey()]));
    }

    /** The cut-off compares as `<=`: a lower id stamped right on it and a higher one a second earlier go out together. */
    public function test_two_diaries_out_of_time_order_at_the_cutoff_come_in_the_same_answer(): void
    {
        $this->travelTo(now()->startOfSecond());
        $lower = $this->diary(['created_at' => now()->subSeconds(SettledFeed::SETTLE_SECONDS)]);
        $higher = $this->diary(['created_at' => now()->subSeconds(SettledFeed::SETTLE_SECONDS + 1)]);

        $this->assertSame([$lower->getKey(), $higher->getKey()], $this->diaries(['after_diary_id' => 0]));
        $this->diaries([], $content);
        $this->assertSame($higher->getKey(), $content['afterDiaryId']);
    }

    /** More hidden rows than one answer reads, so filtering after the limit would lose the last readable one. */
    public function test_a_diary_the_viewer_cannot_read_does_not_shape_an_answer(): void
    {
        $other = Member::factory()->create();
        $first = $this->diary();
        $this->diary($this->young(), Visibility::Private, $other);
        Diary::factory()->count(SettledFeed::SIZE + 1)->create(['member_id' => $other->getKey(), 'visibility' => Visibility::Private, 'created_at' => now()->subMinute()]);
        $last = $this->diary();

        $this->assertSame([$first->getKey(), $last->getKey()], $this->diaries(['after_diary_id' => 0]));
        $this->assertSame([$last->getKey(), $first->getKey()], $this->diaries([], $content));
        $this->assertSame($last->getKey(), $content['afterDiaryId']);
    }

    public function test_the_position_walks_the_same_tier_as_the_feed(): void
    {
        $friend = Member::factory()->create();
        DB::table('friendships')->insert([
            ['member_id' => $friend->getKey(), 'friend_id' => $this->viewer->getKey(), 'created_at' => now()],
            ['member_id' => $this->viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
        ]);
        $blocker = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $this->viewer->getKey(), 'created_at' => now()]);

        $open = $this->diary([], Visibility::Open);
        $members = $this->diary();
        $this->diary([], Visibility::Friends, $friend);
        $this->diary([], Visibility::Private, $this->viewer);
        $this->diary([], Visibility::Members, $blocker);

        $this->assertSame([$open->getKey(), $members->getKey()], $this->diaries(['after_diary_id' => 0]));
        $this->assertSame([$members->getKey(), $open->getKey()], $this->diaries());
    }

    public function test_before_and_a_position_are_not_given_together(): void
    {
        OpenPneServer::tool(ListDiariesTool::class, ['before' => 'x', 'after_diary_id' => 1])->assertHasErrors(['after diary id', 'before']);
    }

    public function test_the_first_page_hands_out_the_newest_settled_id_below_the_first_unsettled_one(): void
    {
        $this->diary(['created_at' => now()->subMinutes(2)]);
        $settled = $this->diary();
        $young = $this->diary($this->young());

        $this->assertSame([$young->getKey(), $settled->getKey()], array_slice($this->diaries([], $content), 0, 2));
        $this->assertSame($settled->getKey(), $content['afterDiaryId']);
        $this->assertFalse($content['hasNewer']);

        // What the first page showed while it was held back comes again rather than being lost.
        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();
        $this->assertSame([$young->getKey()], $this->diaries(['after_diary_id' => $content['afterDiaryId']]));
    }

    /** A clock set back, or a save that waited for its id, leaves a settled id above an unsettled one. */
    public function test_the_start_stays_below_an_unsettled_diary_whatever_settled_ids_sit_above_it(): void
    {
        $settled = $this->diary(['created_at' => now()->subMinutes(2)]);
        $young = $this->diary($this->young());
        $above = $this->diary();

        $this->diaries([], $content);
        $this->assertSame($settled->getKey(), $content['afterDiaryId']);

        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();
        $this->assertSame([$young->getKey(), $above->getKey()], $this->diaries(['after_diary_id' => $content['afterDiaryId']]));
    }

    /** A save with a lower id that has not committed yet when the start is handed out. */
    public function test_a_diary_still_being_saved_when_the_start_is_taken_comes_after_it(): void
    {
        $settled = $this->diary();
        $young = $this->diary(['id' => $settled->getKey() + 10, ...$this->young()]);

        $this->diaries([], $content);
        $start = $content['afterDiaryId'];
        $saving = $this->diary(['id' => $settled->getKey() + 5, ...$this->young()]);
        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();

        $this->assertSame([$saving->getKey(), $young->getKey()], $this->diaries(['after_diary_id' => $start]));
    }

    public function test_there_is_no_start_without_a_settled_diary_on_the_first_page_nor_on_an_older_one(): void
    {
        $this->diaries([], $content);
        $this->assertNull($content['afterDiaryId']);

        $this->diary();
        Diary::factory()->count(20)->create(['member_id' => $this->author->getKey(), ...$this->young()]);
        $this->diaries([], $content);
        $this->assertNull($content['afterDiaryId']);
        $this->assertTrue($content['hasOlder']);

        $this->diaries(['before' => $content['olderCursor']], $content);
        $this->assertCount(1, $content['diaries']);
        $this->assertNull($content['afterDiaryId']);
    }

    public function test_an_answer_after_a_position_loads_its_authors_without_a_query_per_diary(): void
    {
        $withAvatar = function (): void {
            $author = Member::factory()->create();
            MemberImage::factory()->create(['member_id' => $author->getKey()]);
            $this->diary([], Visibility::Members, $author);
        };
        $queries = fn (): int => $this->countApplicationQueries(fn () => OpenPneServer::tool(ListDiariesTool::class, ['after_diary_id' => 0])->assertOk());

        $withAvatar();
        $queries(); // warm the process-wide caches
        $one = $queries();
        foreach (range(2, SettledFeed::SIZE) as $_) {
            $withAvatar();
        }

        $this->assertSame($one, $queries());
    }

    public function test_topics_after_a_position_come_in_the_order_they_were_started(): void
    {
        $group = $this->join($this->group());
        $first = $this->topic($group, ['created_at' => now()->subMinutes(3)]);
        $second = $this->topic($group, ['created_at' => now()->subMinutes(2)]);
        $third = $this->topic($group);
        GroupTopicComment::factory()->create(['group_topic_id' => $first->getKey(), 'created_at' => now()->subSeconds(30)]);
        $first->forceFill(['bumped_at' => now()->subSeconds(30)])->save();

        $this->assertSame([$first->getKey(), $third->getKey(), $second->getKey()], $this->topics([], $content));
        $this->assertSame($third->getKey(), $content['afterTopicId']);

        $this->assertSame([$first->getKey(), $second->getKey(), $third->getKey()], $this->topics(['after_topic_id' => 0], $content));
        $this->assertSame(1, $content['topics'][0]['commentCount']);
        $this->assertSame(['page' => 1, 'hasMore' => false, 'afterTopicId' => $third->getKey(), 'hasNewer' => false], array_diff_key($content, ['topics' => 0]));

        $this->assertSame([], $this->topics(['after_topic_id' => $third->getKey()], $content));
        $this->assertSame($third->getKey(), $content['afterTopicId']);
        $this->assertSame([$third->getKey()], $this->topics(['after_topic_id' => $second->getKey(), 'page' => 1]));
    }

    public function test_the_position_walks_the_joined_groups_or_the_one_board_given(): void
    {
        $joined = $this->join($this->group(TopicReadAccess::MembersOnly));
        $everyone = $this->group(TopicReadAccess::Everyone);
        $closed = $this->group(TopicReadAccess::MembersOnly);
        $mine = $this->topic($joined);
        $open = $this->topic($everyone);
        $this->topic($closed);

        $this->assertSame([$mine->getKey()], $this->topics(['after_topic_id' => 0]));
        $this->assertSame([$open->getKey()], $this->topics(['after_topic_id' => 0, 'group_id' => $everyone->getKey()]));
        OpenPneServer::tool(ListTopicsTool::class, ['after_topic_id' => 0, 'group_id' => $closed->getKey()])->assertHasErrors(['No such group or topic']);
        OpenPneServer::tool(ListTopicsTool::class, ['after_topic_id' => 0, 'group_id' => 999999])->assertHasErrors(['No such group or topic']);
    }

    public function test_a_page_past_1_and_a_position_are_not_given_together(): void
    {
        OpenPneServer::tool(ListTopicsTool::class, ['page' => 2, 'after_topic_id' => 1])->assertHasErrors(['after topic id', 'page']);
        OpenPneServer::tool(ListTopicsTool::class, ['after_topic_id' => -1])->assertHasErrors(['after topic id']);
    }

    public function test_newer_topics_are_reported_past_a_full_answer(): void
    {
        $group = $this->join($this->group());
        GroupTopic::factory()->count(SettledFeed::SIZE + 1)->create(['group_id' => $group->getKey(), 'member_id' => $this->author->getKey(), 'created_at' => now()->subMinute()]);

        $this->assertCount(SettledFeed::SIZE, $this->topics(['after_topic_id' => 0], $content));
        $this->assertTrue($content['hasNewer']);
        $this->assertCount(1, $this->topics(['after_topic_id' => $content['afterTopicId']], $content));
        $this->assertFalse($content['hasNewer']);
    }

    /** Page 1 goes by activity, so threads commented on since push the newest topic off it. */
    public function test_the_topic_start_is_the_newest_settled_topic_whatever_page_1_shows(): void
    {
        $group = $this->join($this->group());
        GroupTopic::factory()->count(SettledFeed::SIZE)->create([
            'group_id' => $group->getKey(),
            'member_id' => $this->author->getKey(),
            'created_at' => now()->subHour(),
            'bumped_at' => now()->subSeconds(30),
        ]);
        $newest = $this->topic($group);

        $this->assertNotContains($newest->getKey(), $this->topics([], $content));
        $this->assertSame($newest->getKey(), $content['afterTopicId']);
        $this->assertNotContains($newest->getKey(), $this->topics(['group_id' => $group->getKey()], $content));
        $this->assertSame($newest->getKey(), $content['afterTopicId']);
    }

    public function test_the_topic_start_stays_below_an_unsettled_topic_whatever_settled_ids_sit_above_it(): void
    {
        $group = $this->join($this->group());
        $settled = $this->topic($group, ['created_at' => now()->subMinutes(2)]);
        $young = $this->topic($group, $this->young());
        $above = $this->topic($group);

        $this->topics([], $content);
        $this->assertSame($settled->getKey(), $content['afterTopicId']);

        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();
        $this->assertSame([$young->getKey(), $above->getKey()], $this->topics(['after_topic_id' => $content['afterTopicId']]));
    }

    public function test_a_topic_still_being_saved_when_the_start_is_taken_comes_after_it(): void
    {
        $group = $this->join($this->group());
        $settled = $this->topic($group);
        $young = $this->topic($group, ['id' => $settled->getKey() + 10, ...$this->young()]);

        $this->topics([], $content);
        $start = $content['afterTopicId'];
        $saving = $this->topic($group, ['id' => $settled->getKey() + 5, ...$this->young()]);
        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();

        $this->assertSame([$saving->getKey(), $young->getKey()], $this->topics(['after_topic_id' => $start]));
    }

    public function test_there_is_no_topic_start_past_page_1_nor_without_a_settled_topic(): void
    {
        $group = $this->join($this->group());

        $this->topics([], $content);
        $this->assertNull($content['afterTopicId']);

        $this->topic($group, $this->young());
        $this->topics([], $content);
        $this->assertNull($content['afterTopicId']);

        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();
        GroupTopic::factory()->count(SettledFeed::SIZE)->create(['group_id' => $group->getKey(), 'member_id' => $this->author->getKey(), 'created_at' => now()->subMinute()]);
        $this->assertNotNull($this->structured(ListTopicsTool::class)['afterTopicId']);
        $this->topics(['page' => 2], $content);
        $this->assertNull($content['afterTopicId']);
        $this->assertFalse($content['hasNewer']);
    }

    public function test_an_answer_after_a_position_loads_its_groups_and_authors_without_a_query_per_topic(): void
    {
        $topicElsewhere = fn () => $this->topic($this->join($this->group()), [], Member::factory()->create());
        $queries = fn (): int => $this->countApplicationQueries(fn () => OpenPneServer::tool(ListTopicsTool::class, ['after_topic_id' => 0])->assertOk());

        $topicElsewhere();
        $queries(); // warm the process-wide caches
        $one = $queries();
        foreach (range(2, SettledFeed::SIZE) as $_) {
            $topicElsewhere();
        }

        $this->assertSame($one, $queries());
    }
}
