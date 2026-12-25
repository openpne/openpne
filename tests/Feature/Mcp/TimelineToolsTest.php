<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Reactions\ReactionVocabulary;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListTimelinePostsTool;
use App\Mcp\Tools\ReadTimelinePostTool;
use App\Models\File;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\TimelinePostImage;
use App\Support\Feature;
use App\Support\Stream\SettledFeed;
use App\Support\Visibility;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

class TimelineToolsTest extends McpTestCase
{
    private Member $viewer;

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Timeline, Feature::Friend, Feature::Block, Feature::Reactions, Feature::Polls] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->viewer = Member::factory()->create();
        $this->author = Member::factory()->create(['name' => 'Hanako']);
        Sanctum::actingAs($this->viewer, McpAbilities::granted(readOnly: true));
    }

    private function posted(array $attributes = [], ?Member $author = null): TimelinePost
    {
        return TimelinePost::factory()->create([
            'member_id' => ($author ?? $this->author)->getKey(),
            'created_at' => now()->subMinute(),
            ...$attributes,
        ]);
    }

    private function replyTo(TimelinePost $post, array $attributes = []): TimelinePost
    {
        return TimelinePost::factory()->replyTo($post)->create(['member_id' => $this->author->getKey(), 'created_at' => now()->subMinute(), ...$attributes]);
    }

    private function befriend(Member $friend): Member
    {
        DB::table('friendships')->insert([
            ['member_id' => $friend->getKey(), 'friend_id' => $this->viewer->getKey(), 'created_at' => now()],
            ['member_id' => $this->viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
        ]);

        return $friend;
    }

    private function block(Member $blocker, Member $blocked): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);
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
    private function listed(array $arguments = [], ?array &$content = null): array
    {
        $content = $this->structured(ListTimelinePostsTool::class, $arguments);

        return array_column($content['posts'], 'timelinePostId');
    }

    private function thread(TimelinePost $post, array $arguments = []): array
    {
        return $this->structured(ReadTimelinePostTool::class, ['timeline_post_id' => $post->getKey(), ...$arguments])['post'];
    }

    private function assertRefused(TimelinePost $post): void
    {
        OpenPneServer::tool(ReadTimelinePostTool::class, ['timeline_post_id' => $post->getKey()])->assertHasErrors(['No such timeline post or member']);
    }

    /** One post of every audience and relation, by what the home feed makes of it. */
    private function audiences(): array
    {
        $friend = $this->befriend(Member::factory()->create());
        $blocker = $this->befriend(Member::factory()->create());
        $this->block($blocker, $this->viewer);

        return [
            'read' => [
                $this->posted(['visibility' => Visibility::Open]),
                $this->posted(),
                $this->posted(['visibility' => Visibility::Friends], $friend),
                $this->posted(['visibility' => Visibility::Private], $this->viewer),
            ],
            'closed' => [
                $this->posted(['visibility' => Visibility::Friends]),
                $this->posted(['visibility' => Visibility::Private]),
                $this->posted(['visibility' => Visibility::Private], $friend),
                $this->posted([], $blocker),
                $this->posted(['visibility' => Visibility::Friends], $blocker),
            ],
        ];
    }

    public function test_the_list_the_walk_and_reading_one_agree_on_what_the_caller_may_see(): void
    {
        ['read' => $read, 'closed' => $closed] = $this->audiences();
        $ids = array_map(fn (TimelinePost $post): int => (int) $post->getKey(), $read);

        $this->assertSame(array_reverse($ids), $this->listed());
        $this->assertSame($ids, $this->listed(['after_timeline_post_id' => 0]));
        foreach ($read as $post) {
            $this->assertSame((int) $post->getKey(), $this->thread($post)['timelinePostId']);
        }
        foreach ($closed as $post) {
            $this->assertRefused($post);
            $this->assertRefused($this->replyTo($post));
        }
    }

    public function test_an_ai_account_sees_what_it_may_see_itself_and_a_block_on_its_owner_reaches_it(): void
    {
        $friend = $this->befriend(Member::factory()->create());
        $blocker = Member::factory()->create();
        $this->block($blocker, $this->viewer);
        $forAll = $this->posted();
        $ofOwner = $this->posted(['visibility' => Visibility::Private], $this->viewer);
        $forOwnersFriend = $this->posted(['visibility' => Visibility::Friends], $friend);
        $ofBlocker = $this->posted([], $blocker);

        Sanctum::actingAs(Member::factory()->aiAccount($this->viewer)->create(), McpAbilities::granted(readOnly: true));

        $this->assertSame([$forAll->getKey()], $this->listed());
        $this->assertSame([$forAll->getKey()], $this->listed(['after_timeline_post_id' => 0]));
        foreach ([$ofOwner, $forOwnersFriend, $ofBlocker] as $post) {
            $this->assertRefused($post);
        }
        OpenPneServer::tool(ListTimelinePostsTool::class, ['member_id' => $blocker->getKey()])->assertHasErrors(['No such timeline post or member']);
    }

    public function test_one_members_posts_are_those_the_caller_may_see(): void
    {
        $other = $this->posted([], Member::factory()->create());
        $seen = $this->posted();
        $this->replyTo($other);
        $friendsOnly = $this->posted(['visibility' => Visibility::Friends]);

        $this->assertSame([$seen->getKey()], $this->listed(['member_id' => $this->author->getKey()], $content));
        $this->assertNull($content['afterTimelinePostId']);

        $this->befriend($this->author);
        $this->assertSame([$friendsOnly->getKey(), $seen->getKey()], $this->listed(['member_id' => $this->author->getKey()]));

        $this->block($this->author, $this->viewer);
        foreach ([$this->author->getKey(), 999999] as $id) {
            OpenPneServer::tool(ListTimelinePostsTool::class, ['member_id' => $id])->assertHasErrors(['No such timeline post or member']);
        }
    }

    public function test_a_tag_is_read_with_or_without_its_mark_and_opens_no_audience(): void
    {
        $tagged = $this->posted(['body' => 'Off to the #Picnic']);
        $closed = $this->posted(['body' => '#picnic', 'visibility' => Visibility::Private]);
        foreach ([[$tagged, 11], [$closed, 0]] as [$post, $offset]) {
            $post->tags()->create(['tag' => 'picnic', 'offset' => $offset, 'length' => 7]);
        }
        $this->posted();

        foreach (['picnic', '#Picnic', '＃ＰＩＣＮＩＣ'] as $tag) {
            $this->assertSame([$tagged->getKey()], $this->listed(['tag' => $tag], $content));
        }
        $this->assertNull($content['afterTimelinePostId']);
        $this->assertSame([], $this->listed(['tag' => 'pic']));
    }

    public function test_older_pages_are_read_by_cursor_and_a_bad_one_is_refused(): void
    {
        $posts = collect(range(1, 25))->map(fn (int $n) => $this->posted(['created_at' => now()->subMinutes(100 - $n)]));

        $newest = $this->listed([], $content);
        $this->assertCount(20, $newest);
        $this->assertTrue($content['hasOlder']);
        $older = $this->listed(['before' => $content['olderCursor']], $content);

        $this->assertSame($posts->reverse()->map->getKey()->values()->all(), [...$newest, ...$older]);
        $this->assertFalse($content['hasOlder']);
        $this->assertNull($content['afterTimelinePostId']);
        OpenPneServer::tool(ListTimelinePostsTool::class, ['before' => 'nonsense'])->assertHasErrors(['No such timeline post']);
    }

    public function test_arguments_that_do_not_go_together_are_refused(): void
    {
        foreach ([
            ['member_id' => 1, 'tag' => 'x'],
            ['member_id' => 1, 'after_timeline_post_id' => 1],
            ['tag' => 'x', 'after_timeline_post_id' => 1],
            ['after_timeline_post_id' => 1, 'before' => 'x'],
        ] as $arguments) {
            OpenPneServer::tool(ListTimelinePostsTool::class, $arguments)
                ->assertHasErrors(array_map(fn (string $name): string => $name === 'tag' ? __('validation.attributes.tag') : str_replace('_', ' ', $name), array_keys($arguments)));
        }
    }

    public function test_the_walk_sends_each_new_post_once_from_the_start_the_list_hands_out(): void
    {
        $settled = $this->posted();
        $young = $this->posted(['created_at' => now()]);

        $this->listed([], $content);
        $this->assertSame($settled->getKey(), $content['afterTimelinePostId']);

        $this->assertSame([$young->getKey()], $this->listed(['after_timeline_post_id' => $settled->getKey()], $content));
        $this->replyTo($settled, ['created_at' => now()]);
        $this->assertSame([], $this->listed(['after_timeline_post_id' => $content['afterTimelinePostId']], $content));
        $this->assertSame($young->getKey(), $content['afterTimelinePostId']);
    }

    /** Two replies to one post do not wait for each other, so the higher id can be there first. */
    public function test_a_new_reply_is_shown_at_once_and_the_position_stays_below_one_being_saved(): void
    {
        $post = $this->posted(['created_at' => now()->subHour()]);
        $first = $this->replyTo($post, ['created_at' => now()]);
        $saving = $this->replyTo($post);
        DB::table('timeline_posts')->where('id', $saving->getKey())->delete();
        $last = $this->replyTo($post, ['created_at' => now()]);

        $thread = $this->thread($post);
        $this->assertSame([$first->getKey(), $last->getKey()], array_column($thread['replies'], 'timelinePostId'));
        $this->assertSame($first->getKey(), $thread['lastReplyId']);

        $this->replyTo($post, ['id' => $saving->getKey(), 'created_at' => now()]);
        $rest = $this->thread($post, ['after_reply_id' => $first->getKey()]);
        $this->assertSame([$saving->getKey(), $last->getKey()], array_column($rest['replies'], 'timelinePostId'));
        $this->assertSame($last->getKey(), $rest['lastReplyId']);
    }

    public function test_a_thread_does_not_ask_to_be_read_on_from_where_it_was(): void
    {
        $post = $this->posted();
        DB::table('timeline_posts')->where('id', $this->replyTo($post)->getKey())->delete();
        foreach (range(0, SettledFeed::SIZE) as $_) {
            $this->replyTo($post, ['created_at' => now()]);
        }

        $thread = $this->thread($post);
        $this->assertCount(SettledFeed::SIZE, $thread['replies']);
        $this->assertSame([false, 0], [$thread['hasMoreReplies'], $thread['lastReplyId']]);

        $this->travel(SettledFeed::SETTLE_SECONDS + 1)->seconds();
        $thread = $this->thread($post);
        $this->assertSame([true, $thread['replies'][SettledFeed::SIZE - 1]['timelinePostId']], [$thread['hasMoreReplies'], $thread['lastReplyId']]);
    }

    public function test_a_thread_is_read_a_page_at_a_time_and_from_the_id_of_a_reply(): void
    {
        $post = $this->posted();
        $replies = collect(range(1, SettledFeed::SIZE + 2))->map(fn () => $this->replyTo($post)->getKey());
        $this->replyTo($this->posted());

        $page = $this->thread(TimelinePost::findOrFail($replies->last()));
        $this->assertSame($post->getKey(), $page['timelinePostId']);
        $this->assertSame(SettledFeed::SIZE + 2, $page['replyCount']);
        $this->assertTrue($page['hasMoreReplies']);
        $rest = $this->thread($post, ['after_reply_id' => $page['lastReplyId']]);
        $this->assertFalse($rest['hasMoreReplies']);
        $this->assertSame($replies->all(), array_column([...$page['replies'], ...$rest['replies']], 'timelinePostId'));

        $empty = $this->thread($post, ['after_reply_id' => $rest['lastReplyId']]);
        $this->assertSame([[], $rest['lastReplyId']], [$empty['replies'], $empty['lastReplyId']]);
        $this->assertSame(0, $this->thread($this->posted())['lastReplyId']);
    }

    public function test_a_post_and_a_reply_carry_what_a_member_sees_under_them(): void
    {
        $post = $this->posted(['body' => 'Which day?', 'edited_at' => now()]);
        CreatePoll::in($post, new PollDraft('Which day?', ['Sat', 'Sun']));
        foreach (['image/png', 'application/pdf'] as $type) {
            TimelinePostImage::factory()->create(['timeline_post_id' => $post->getKey(), 'file_id' => File::factory()->create(['type' => $type])->getKey()]);
        }
        $reply = $this->replyTo($post, ['body' => '@You Sunday']);
        $reply->mentions()->create(['member_id' => $this->viewer->getKey(), 'offset' => 0, 'length' => 4]);
        [$first, $second] = ReactionVocabulary::all();
        foreach ([[$post, $this->author, $first], [$post, $this->viewer, $second], [$reply, $this->author, $first]] as [$on, $by, $emoji]) {
            DB::table('reactions')->insert(['reactable_type' => $on->getMorphClass(), 'reactable_id' => $on->getKey(), 'member_id' => $by->getKey(), 'emoji' => $emoji, 'created_at' => now()]);
        }

        $thread = $this->thread($post);
        $this->assertSame(['Which day?', 'Hanako', false, 'members', 1, 1, 1, []], array_map(fn (string $key) => $thread[$key], ['body', 'authorName', 'authorIsAi', 'visibility', 'replyCount', 'imageCount', 'fileCount', 'mentions']));
        $this->assertSame('Which day?', $thread['poll']['question']);
        $this->assertNotNull($thread['editedAt']);
        $this->assertSame([['emoji' => $first, 'count' => 1, 'mine' => false], ['emoji' => $second, 'count' => 1, 'mine' => true]], $thread['reactions']);
        $this->assertSame([$this->viewer->getKey()], $thread['replies'][0]['mentions']);
        $this->assertSame([['emoji' => $first, 'count' => 1, 'mine' => false]], $thread['replies'][0]['reactions']);

        $row = array_diff_key($thread, ['replies' => 0, 'hasMoreReplies' => 0, 'lastReplyId' => 0]);
        $this->assertSame([$row], $this->structured(ListTimelinePostsTool::class)['posts']);
        $this->assertSame([$row], $this->structured(ListTimelinePostsTool::class, ['after_timeline_post_id' => 0])['posts']);
    }

    public function test_the_unit_switched_off_takes_both_tools_away(): void
    {
        $this->setSnsSetting(Feature::Timeline->settingKey(), false);

        $this->assertFalse((new ListTimelinePostsTool)->shouldRegister());
        $this->assertFalse((new ReadTimelinePostTool)->shouldRegister());
    }

    public function test_a_page_costs_no_query_per_post_or_reply(): void
    {
        $calls = [
            fn (TimelinePost $post) => OpenPneServer::tool(ListTimelinePostsTool::class),
            fn (TimelinePost $post) => OpenPneServer::tool(ListTimelinePostsTool::class, ['after_timeline_post_id' => 0]),
            fn (TimelinePost $post) => OpenPneServer::tool(ReadTimelinePostTool::class, ['timeline_post_id' => $post->getKey()]),
        ];
        $post = $this->posted();
        $more = function () use ($post): void {
            $this->posted([], Member::factory()->create());
            $this->replyTo($post, ['member_id' => Member::factory()->create()->getKey()]);
        };
        $queries = fn (): array => array_map(fn ($call): int => $this->countApplicationQueries(fn () => $call($post)->assertOk()), $calls);

        $more();
        $queries(); // warm the process-wide caches
        $one = $queries();
        foreach (range(1, 10) as $_) {
            $more();
        }

        $this->assertSame($one, $queries());
    }
}
