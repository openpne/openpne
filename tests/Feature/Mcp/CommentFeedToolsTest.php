<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\Queries\TopicCommentFeed;
use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListDiaryCommentsTool;
use App\Mcp\Tools\ListTopicCommentsTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\Stream\SettledFeed;
use App\Support\Visibility;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

class CommentFeedToolsTest extends McpTestCase
{
    private Member $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewer = Member::factory()->create();
        Sanctum::actingAs($this->viewer, [McpAbilities::READ]);
    }

    private function settled(int $secondsAgo = 60): Carbon
    {
        return now()->subSeconds($secondsAgo);
    }

    private function diary(Visibility $visibility = Visibility::Members, ?Member $author = null, array $attributes = []): Diary
    {
        return Diary::factory()->create([
            'member_id' => ($author ?? Member::factory()->create())->getKey(),
            'visibility' => $visibility,
            ...$attributes,
        ]);
    }

    private function onDiary(Diary $diary, ?Carbon $at = null, array $attributes = []): DiaryComment
    {
        return DiaryComment::factory()->create([
            'diary_id' => $diary->getKey(),
            'created_at' => $at ?? $this->settled(),
            ...$attributes,
        ]);
    }

    /** An id nobody can read, as one of a comment still being saved is. */
    private function beingSaved(): int
    {
        $comment = $this->onDiary($this->diary());
        DB::table('diary_comments')->where('id', $comment->getKey())->delete();

        return (int) $comment->getKey();
    }

    /** Commits a comment under $id right after the first statement that reads comments, before the ones that follow it. */
    private function savedDuringTheNextRead(Diary $diary, int $id): void
    {
        $saved = false;
        DB::listen(function (QueryExecuted $query) use (&$saved, $diary, $id): void {
            if (! $saved && str_contains($query->sql, 'diary_comments')) {
                $saved = true;
                $this->onDiary($diary, now(), ['id' => $id]);
            }
        });
    }

    private function onTopic(GroupTopic $topic, ?Carbon $at = null): GroupTopicComment
    {
        return GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'created_at' => $at ?? $this->settled()]);
    }

    private function topicIn(Group $group): GroupTopic
    {
        return GroupTopic::factory()->create(['group_id' => $group->getKey()]);
    }

    /** @return list<int> */
    private function ids(string $tool, array $arguments = [], ?array &$content = null): array
    {
        OpenPneServer::tool($tool, $arguments)
            ->assertOk()
            ->assertStructuredContent(function ($json) use (&$content) {
                $content = $json->toArray();
                $json->etc();
            });

        return array_column($content['comments'], 'id');
    }

    public function test_new_comments_on_old_entries_come_oldest_first_from_a_position(): void
    {
        $author = Member::factory()->create();
        $old = $this->diary(author: $author, attributes: ['title' => 'Last year', 'created_at' => now()->subYear()]);
        $first = $this->onDiary($old, $this->settled(120), ['body' => 'first']);
        $second = $this->onDiary($this->diary(), $this->settled(90));
        $third = $this->onDiary($old, $this->settled(60));

        OpenPneServer::tool(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $first->getKey()])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->has('comments', 2)
                ->where('comments.0.id', $second->getKey())
                ->where('comments.1.id', $third->getKey())
                ->where('comments.1.diaryId', $old->getKey())
                ->where('comments.1.diaryTitle', 'Last year')
                ->where('comments.1.number', $third->number)
                ->where('comments.1.authorId', $third->member_id)
                ->where('hasMore', false)
                ->where('lastDiaryCommentId', $third->getKey())
                ->etc());

        OpenPneServer::tool(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $third->getKey()])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->has('comments', 0)
                ->where('hasMore', false)
                ->where('lastDiaryCommentId', $third->getKey()));
    }

    public function test_the_diary_feed_is_the_membership_tier_only(): void
    {
        $friend = Member::factory()->create();
        DB::table('friendships')->insert([
            ['member_id' => $friend->getKey(), 'friend_id' => $this->viewer->getKey(), 'created_at' => now()],
            ['member_id' => $this->viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
        ]);
        $blocker = Member::factory()->create();
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $this->viewer->getKey(), 'created_at' => now()]);

        $open = $this->onDiary($this->diary(Visibility::Open));
        $members = $this->onDiary($this->diary(Visibility::Members));
        $this->onDiary($this->diary(Visibility::Friends, $friend));
        $this->onDiary($this->diary(Visibility::Private, $this->viewer));
        $this->onDiary($this->diary(Visibility::Members, $blocker));

        $this->assertSame([$open->getKey(), $members->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0]));
        $this->assertSame([$open->getKey(), $members->getKey()], $this->ids(ListDiaryCommentsTool::class));
    }

    public function test_a_page_stops_before_the_first_unsettled_comment_even_with_settled_ones_above_it(): void
    {
        $diary = $this->diary();
        $before = $this->onDiary($diary);
        $this->beingSaved();
        // A lower id stamped later than the id above it, both committed: the page stops rather than filters.
        $young = $this->onDiary($diary, now()->subSeconds(SettledFeed::SETTLE_SECONDS - 5));
        $this->onDiary($diary, $this->settled());

        $this->assertSame([$before->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0]));
        $this->assertSame([$before->getKey()], $this->ids(ListDiaryCommentsTool::class));
        $this->assertSame([], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]));

        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();

        $this->assertCount(2, $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]));
        $this->assertSame($young->getKey(), $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()])[0]);
    }

    public function test_a_new_comment_comes_at_once_while_no_id_below_it_is_missing(): void
    {
        $diary = $this->diary();
        $before = $this->onDiary($diary);
        $this->onDiary($this->diary(Visibility::Private), now());
        $first = $this->onDiary($diary, now());
        $second = $this->onDiary($diary, now());

        $this->assertSame([$first->getKey(), $second->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]));
        $this->assertSame([$before->getKey(), $first->getKey(), $second->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0]));
    }

    public function test_a_page_ends_at_the_id_of_a_comment_still_being_saved_and_goes_on_once_it_is_there(): void
    {
        $diary = $this->diary();
        $before = $this->onDiary($diary);
        $first = $this->onDiary($diary, now());
        $saving = $this->beingSaved();
        $last = $this->onDiary($diary, now());

        $this->assertSame([$first->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()], $content));
        $this->assertFalse($content['hasMore']);
        $this->assertSame([], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $first->getKey()]));

        $this->onDiary($diary, now(), ['id' => $saving]);

        $this->assertSame([$saving, $last->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $first->getKey()]));
    }

    public function test_an_id_missing_below_a_settled_comment_holds_nothing_back(): void
    {
        $diary = $this->diary();
        $before = $this->onDiary($diary);
        $this->beingSaved();
        $settled = $this->onDiary($diary);
        $new = $this->onDiary($diary, now());

        $this->assertSame([$settled->getKey(), $new->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]));
    }

    /** The save is slower than the wait, and only what the viewer can read says when the gap below is given up. */
    public function test_a_hidden_comment_does_not_let_a_newer_one_past_a_slow_save(): void
    {
        $diary = $this->diary();
        $before = $this->onDiary($diary);
        $slow = $this->beingSaved();
        $this->onDiary($this->diary(Visibility::Private), $this->settled(SettledFeed::SETTLE_SECONDS + 1));
        $new = $this->onDiary($diary, now());
        $after = ['after_diary_comment_id' => $before->getKey()];

        $this->assertSame([], $this->ids(ListDiaryCommentsTool::class, $after), "The page passed id {$slow}.");

        $this->travel(10)->minutes();
        $newest = $this->onDiary($diary, now());
        $this->assertSame([$new->getKey(), $newest->getKey()], $this->ids(ListDiaryCommentsTool::class, $after));
    }

    public function test_an_id_long_missing_below_a_hidden_comment_holds_nothing_back(): void
    {
        $diary = $this->diary();
        $before = $this->onDiary($diary);
        $this->beingSaved();
        $this->onDiary($this->diary(Visibility::Private), $this->settled(3600));
        $new = $this->onDiary($diary, now());

        $this->assertSame([$new->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]));
    }

    public function test_a_comment_saved_while_the_page_is_read_is_on_it(): void
    {
        $diary = $this->diary();
        $before = $this->onDiary($diary);
        $saving = $this->beingSaved();
        $last = $this->onDiary($diary, now());
        $this->savedDuringTheNextRead($diary, $saving);

        $this->assertSame([$saving, $last->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]));
    }

    /** Two are missing, and the higher one is saved first, between the two reads of one call. */
    public function test_a_comment_saved_while_the_page_is_read_does_not_carry_it_past_one_still_missing(): void
    {
        $diary = $this->diary();
        $before = $this->onDiary($diary);
        $lower = $this->beingSaved();
        $higher = $this->beingSaved();
        $this->onDiary($diary, now());
        $this->savedDuringTheNextRead($diary, $higher);

        $ids = $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]);

        $this->assertDatabaseHas('diary_comments', ['id' => $higher]);
        $this->assertSame([], $ids, "The page passed id {$lower}.");
    }

    /** More hidden rows than one page reads, so filtering after the limit would lose the last readable one. */
    public function test_a_comment_the_viewer_cannot_read_does_not_stop_a_page(): void
    {
        $readable = $this->diary();
        $before = $this->onDiary($readable);
        $hidden = $this->diary(Visibility::Private);
        $this->onDiary($hidden, now());
        DiaryComment::factory()->count(SettledFeed::SIZE + 1)->create(['diary_id' => $hidden->getKey(), 'created_at' => $this->settled()]);
        $after = $this->onDiary($readable);

        $this->assertSame([$before->getKey(), $after->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0]));
        $this->assertSame([$before->getKey(), $after->getKey()], $this->ids(ListDiaryCommentsTool::class));
    }

    /** PHP reads a repeated wall-clock hour at its earlier offset, so instants would make a fresh comment look an hour old. */
    public function test_a_clock_set_back_holds_comments_back_rather_than_releasing_them(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            $this->travelTo(Carbon::parse('2026-11-01 07:00:05', 'UTC'));
            $diary = $this->diary();
            $before = $this->onDiary($diary);
            $this->beingSaved();
            $fresh = $this->onDiary($diary);
            // Now is 02:00:05 EST, just past the repeated hour; the comment was stamped ten seconds ago, in its second pass.
            DB::table('diary_comments')->where('id', $before->getKey())->update(['created_at' => '2026-11-01 00:30:00']);
            DB::table('diary_comments')->where('id', $fresh->getKey())->update(['created_at' => '2026-11-01 01:59:55']);

            $this->assertSame([$before->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0]));
            $this->assertSame([$before->getKey()], $this->ids(ListDiaryCommentsTool::class));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function test_more_is_reported_only_for_a_settled_comment_past_the_page(): void
    {
        $diary = $this->diary();
        $comments = collect(range(1, SettledFeed::SIZE))->map(fn () => $this->onDiary($diary));

        $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0], $content);
        $this->assertCount(SettledFeed::SIZE, $content['comments']);
        $this->assertFalse($content['hasMore']);

        $this->beingSaved();
        $young = $this->onDiary($diary, now());
        $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0], $content);
        $this->assertFalse($content['hasMore']);
        $this->assertSame($comments->last()->getKey(), $content['lastDiaryCommentId']);

        $young->forceFill(['created_at' => $this->settled()])->save();
        $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0], $content);
        $this->assertTrue($content['hasMore']);
        $this->assertSame($comments->last()->getKey(), $content['lastDiaryCommentId']);
    }

    public function test_without_a_position_it_starts_at_the_newest_settled_comments(): void
    {
        $diary = $this->diary();
        $comments = collect(range(1, SettledFeed::SIZE + 5))->map(fn () => $this->onDiary($diary));
        $this->onDiary($diary, now());

        $ids = $this->ids(ListDiaryCommentsTool::class, [], $content);

        $this->assertSame($comments->slice(5)->map->getKey()->values()->all(), $ids);
        $this->assertFalse($content['hasMore']);
        $this->assertSame($comments->last()->getKey(), $content['lastDiaryCommentId']);
    }

    public function test_a_burst_of_unsettled_comments_does_not_empty_the_start(): void
    {
        $diary = $this->diary();
        $settled = collect(range(1, 3))->map(fn () => $this->onDiary($diary));
        DiaryComment::factory()->count(2 * SettledFeed::SIZE + 1)->create(['diary_id' => $diary->getKey(), 'created_at' => now()]);

        $this->assertSame($settled->map->getKey()->values()->all(), $this->ids(ListDiaryCommentsTool::class));
    }

    /** Older-stamped ids above an unsettled one: saves that waited for their id, short of the lookback. */
    public function test_the_start_stays_below_an_unsettled_comment_however_many_ids_sit_above_it(): void
    {
        $diary = $this->diary();
        $settled = $this->onDiary($diary, $this->settled(SettledFeed::LOOKBACK_SECONDS * 2));
        $young = $this->onDiary($diary, now());
        DiaryComment::factory()->count(2 * SettledFeed::SIZE + 1)->create([
            'diary_id' => $diary->getKey(),
            'created_at' => now()->subSeconds(SettledFeed::SETTLE_SECONDS + 10),
        ]);

        $ids = $this->ids(ListDiaryCommentsTool::class, [], $content);

        $this->assertSame([$settled->getKey()], $ids);
        $this->assertLessThan($young->getKey(), $content['lastDiaryCommentId']);
    }

    /** An old-stamped hidden row above an unsettled readable one, as a long wait for an id or a clock set back leaves. */
    public function test_a_hidden_comment_does_not_move_where_the_start_stops(): void
    {
        $readable = $this->diary();
        $hidden = $this->diary(Visibility::Private);
        $young = $this->onDiary($readable, now());
        $this->assertSame([], $this->ids(ListDiaryCommentsTool::class));

        $this->onDiary($hidden, $this->settled(SettledFeed::LOOKBACK_SECONDS * 2));

        $this->assertSame([], $this->ids(ListDiaryCommentsTool::class));
        $this->travel(SettledFeed::SETTLE_SECONDS + 1)->seconds();
        $this->assertSame([$young->getKey()], $this->ids(ListDiaryCommentsTool::class));
    }

    public function test_a_position_past_the_newest_is_an_empty_page(): void
    {
        $comment = $this->onDiary($this->diary());

        OpenPneServer::tool(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $comment->getKey() + 1000])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->has('comments', 0)
                ->where('lastDiaryCommentId', $comment->getKey() + 1000)
                ->etc());
        OpenPneServer::tool(ListDiaryCommentsTool::class, ['after_diary_comment_id' => -1])->assertHasErrors(['after diary comment id']);
    }

    public function test_topic_comments_come_from_every_board_the_viewer_may_read(): void
    {
        $everyone = $this->group(TopicReadAccess::Everyone);
        $joined = $this->group(TopicReadAccess::MembersOnly);
        $closed = $this->group(TopicReadAccess::MembersOnly);
        DB::table('group_members')->insert(['group_id' => $joined->getKey(), 'member_id' => $this->viewer->getKey(), 'created_at' => now(), 'updated_at' => now()]);

        $topic = $this->topicIn($everyone);
        $a = $this->onTopic($topic);
        $b = $this->onTopic($this->topicIn($joined));
        $this->onTopic($this->topicIn($closed));

        OpenPneServer::tool(ListTopicCommentsTool::class, ['after_topic_comment_id' => 0])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->has('comments', 2)
                ->where('comments.0.id', $a->getKey())
                ->where('comments.0.topicId', $topic->getKey())
                ->where('comments.0.topicTitle', $topic->name)
                ->where('comments.0.groupId', $everyone->getKey())
                ->where('comments.0.groupName', $everyone->name)
                ->where('comments.1.id', $b->getKey())
                ->where('lastTopicCommentId', $b->getKey())
                ->etc());

        $this->assertSame([$b->getKey()], $this->ids(ListTopicCommentsTool::class, ['after_topic_comment_id' => $a->getKey()]));
        $this->assertSame([], $this->ids(ListTopicCommentsTool::class, ['after_topic_comment_id' => $b->getKey()], $content));
        $this->assertSame($b->getKey(), $content['lastTopicCommentId']);
        $this->assertSame([$b->getKey()], $this->ids(ListTopicCommentsTool::class, ['group_id' => $joined->getKey()]));
        OpenPneServer::tool(ListTopicCommentsTool::class, ['group_id' => $closed->getKey()])->assertHasErrors(['No such group or topic']);
        OpenPneServer::tool(ListTopicCommentsTool::class, ['group_id' => 999999])->assertHasErrors(['No such group or topic']);
    }

    public function test_a_given_group_narrows_the_readable_boards_rather_than_replacing_them(): void
    {
        $closed = $this->group(TopicReadAccess::MembersOnly);
        $this->onTopic($this->topicIn($closed));

        $page = app(TopicCommentFeed::class)($this->viewer, $closed, 0);

        $this->assertTrue($page['rows']->isEmpty());
    }

    public function test_switching_a_feature_off_takes_its_feed_away(): void
    {
        $this->assertTrue((new ListDiaryCommentsTool)->shouldRegister());
        $this->assertTrue((new ListTopicCommentsTool)->shouldRegister());

        $this->setSnsSetting(SnsSettingKey::FeatureDiaryEnabled, false);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);

        $this->assertFalse((new ListDiaryCommentsTool)->shouldRegister());
        $this->assertFalse((new ListTopicCommentsTool)->shouldRegister());
    }

    public function test_a_switched_off_feed_cannot_be_called_by_name(): void
    {
        $token = $this->token($this->viewer, [McpAbilities::READ]);
        $call = fn (string $name) => $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => []],
        ], ['Authorization' => 'Bearer '.$token]);
        $refused = function (string $name) use ($call): void {
            $call($name)->assertStatus(400)->assertJsonPath('error.message', "Tool [{$name}] not found.");
            $this->freshRequestState();
        };

        foreach (['list-diary-comments', 'list-topic-comments'] as $name) {
            $call($name)->assertOk()->assertJsonPath('result.structuredContent.hasMore', false);
            $this->freshRequestState();
        }

        $this->setSnsSetting(SnsSettingKey::FeatureDiaryEnabled, false);
        $refused('list-diary-comments');

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $refused('list-topic-comments');
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, true);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);
        $refused('list-topic-comments');
    }
}
