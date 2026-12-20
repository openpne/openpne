<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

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

        // Nothing new: an empty page that hands the position back.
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
        // A lower id stamped later than the id above it: the stamp/commit order a slow save produces.
        $young = $this->onDiary($diary, now()->subSeconds(SettledFeed::SETTLE_SECONDS - 5));
        $this->onDiary($diary, $this->settled());

        $this->assertSame([$before->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0]));
        $this->assertSame([$before->getKey()], $this->ids(ListDiaryCommentsTool::class));
        $this->assertSame([], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]));

        $this->travel(SettledFeed::SETTLE_SECONDS)->seconds();

        $this->assertCount(2, $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()]));
        $this->assertSame($young->getKey(), $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => $before->getKey()])[0]);
    }

    public function test_a_comment_the_viewer_cannot_read_does_not_stop_a_page(): void
    {
        $readable = $this->diary();
        $before = $this->onDiary($readable);
        $this->onDiary($this->diary(Visibility::Private), now());
        $after = $this->onDiary($readable);

        $this->assertSame([$before->getKey(), $after->getKey()], $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0]));
    }

    public function test_more_is_reported_only_for_a_settled_comment_past_the_page(): void
    {
        $diary = $this->diary();
        $comments = collect(range(1, SettledFeed::SIZE))->map(fn () => $this->onDiary($diary));

        $this->ids(ListDiaryCommentsTool::class, ['after_diary_comment_id' => 0], $content);
        $this->assertCount(SettledFeed::SIZE, $content['comments']);
        $this->assertFalse($content['hasMore']);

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

        $this->assertSame([$b->getKey()], $this->ids(ListTopicCommentsTool::class, ['group_id' => $joined->getKey()]));
        OpenPneServer::tool(ListTopicCommentsTool::class, ['group_id' => $closed->getKey()])->assertHasErrors(['No such group or topic']);
        OpenPneServer::tool(ListTopicCommentsTool::class, ['group_id' => 999999])->assertHasErrors(['No such group or topic']);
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
}
