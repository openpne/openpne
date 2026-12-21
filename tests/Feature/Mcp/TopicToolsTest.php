<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\Queries\ListGroupTopics;
use App\Features\GroupTopic\Queries\ListJoinedGroupTopics;
use App\Features\GroupTopic\Serializers\McpGroupTopicSerializer;
use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListTopicsTool;
use App\Mcp\Tools\ReadTopicTool;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\GroupTopicCommentImage;
use App\Models\GroupTopicImage;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\SnsSettingKey;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

class TopicToolsTest extends McpTestCase
{
    private function topic(Group $group, ?Member $author = null, array $attributes = []): GroupTopic
    {
        return GroupTopic::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => ($author ?? Member::factory()->create())->getKey(),
            ...$attributes,
        ]);
    }

    private function comment(GroupTopic $topic, ?Member $author = null, array $attributes = []): GroupTopicComment
    {
        return GroupTopicComment::factory()->create([
            'group_topic_id' => $topic->getKey(),
            'member_id' => ($author ?? Member::factory()->create())->getKey(),
            ...$attributes,
        ]);
    }

    public function test_a_board_lists_its_topics_most_recently_active_first(): void
    {
        $group = $this->group();
        $author = Member::factory()->create();
        $quiet = $this->topic($group, $author, ['name' => 'Quiet', 'created_at' => now()->subDays(2), 'bumped_at' => now()->subDays(2)]);
        $lifted = $this->topic($group, $author, [
            'name' => 'Lifted',
            'body' => 'the opening post',
            'created_at' => now()->subDays(3),
            'bumped_at' => now()->subHour(),
            'edited_at' => now()->subDays(1),
        ]);
        $this->comment($lifted);

        Sanctum::actingAs(Member::factory()->create(), [McpAbilities::READ]);

        OpenPneServer::tool(ListTopicsTool::class, ['group_id' => $group->getKey()])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('topics.0.topicId', $lifted->getKey())
                ->where('topics.0.groupId', $group->getKey())
                ->where('topics.0.groupName', $group->name)
                ->where('topics.0.title', 'Lifted')
                ->where('topics.0.excerpt', 'the opening post')
                ->where('topics.0.commentCount', 1)
                ->where('topics.0.authorId', $author->getKey())
                ->where('topics.0.authorName', $author->name)
                ->where('topics.0.authorIsAi', false)
                ->where('topics.0.createdAt', $lifted->created_at->toIso8601String())
                ->where('topics.0.bumpedAt', $lifted->bumped_at->toIso8601String())
                ->where('topics.0.editedAt', $lifted->edited_at->toIso8601String())
                ->where('topics.1.topicId', $quiet->getKey())
                ->where('topics.1.editedAt', null)
                ->where('page', 1)
                ->where('hasMore', false)
                ->where('afterTopicId', $quiet->getKey())
                ->where('hasNewer', false));
    }

    public function test_without_a_group_it_lists_the_joined_groups_only(): void
    {
        $joined = $this->group(TopicReadAccess::MembersOnly);
        $viewer = $this->memberOf($joined);
        $mine = $this->topic($joined);
        $this->topic($this->group());

        Sanctum::actingAs($viewer, [McpAbilities::READ]);

        OpenPneServer::tool(ListTopicsTool::class)
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->has('topics', 1)
                ->where('topics.0.topicId', $mine->getKey())
                ->where('topics.0.groupName', $joined->name)
                ->etc());
    }

    /** The screens' Queries resolve the page from the HTTP request, which on /mcp is not where the argument is. */
    public function test_the_page_argument_reaches_both_lists(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        foreach (range(1, ListJoinedGroupTopics::PER_PAGE + 1) as $i) {
            $this->topic($group, attributes: ['bumped_at' => now()->subMinutes($i)]);
        }
        Sanctum::actingAs($viewer, [McpAbilities::READ]);

        $topics = function (array $arguments): array {
            $ids = [];
            OpenPneServer::tool(ListTopicsTool::class, $arguments)
                ->assertOk()
                ->assertStructuredContent(function ($json) use (&$ids) {
                    $ids = collect($json->toArray()['topics'])->pluck('topicId')->all();
                    $json->etc();
                });

            return $ids;
        };

        $first = $topics(['group_id' => $group->getKey()]);
        $second = $topics(['group_id' => $group->getKey(), 'page' => 2]);
        $this->assertCount(ListGroupTopics::PER_PAGE, $first);
        $this->assertNotEmpty($second);
        $this->assertSame([], array_intersect($first, $second));

        $this->assertCount(ListJoinedGroupTopics::PER_PAGE, $topics([]));
        $this->assertCount(1, $topics(['page' => 2]));
        $this->assertSame([], $topics(['page' => 3]));
    }

    public function test_an_omitted_page_is_the_first_whatever_the_http_request_carries(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        foreach (range(1, ListJoinedGroupTopics::PER_PAGE + 1) as $i) {
            $this->topic($group, attributes: ['bumped_at' => now()->subMinutes($i)]);
        }
        $token = $this->token($viewer, [McpAbilities::READ]);

        foreach ([[], ['group_id' => $group->getKey()], ['page' => null], ['group_id' => $group->getKey(), 'page' => null]] as $arguments) {
            $this->postJson('/mcp?page=2', [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => 'list-topics', 'arguments' => $arguments],
            ], ['Authorization' => 'Bearer '.$token])
                ->assertOk()
                ->assertJsonPath('result.structuredContent.page', 1)
                ->assertJsonPath('result.structuredContent.hasMore', true);
            $this->freshRequestState();
        }
    }

    public function test_the_page_is_capped(): void
    {
        Sanctum::actingAs(Member::factory()->create(), [McpAbilities::READ]);

        OpenPneServer::tool(ListTopicsTool::class, ['page' => 1001])->assertHasErrors(['page']);
        OpenPneServer::tool(ListTopicsTool::class, ['page' => 0])->assertHasErrors(['page']);
        OpenPneServer::tool(ListTopicsTool::class, ['page' => 1000])->assertOk();
    }

    public function test_the_last_page_served_does_not_offer_another(): void
    {
        $page = fn (int $number) => McpGroupTopicSerializer::topics(
            new LengthAwarePaginator([], 100_000, 50, $number),
            null,
        )['hasMore'];

        $this->assertTrue($page(McpGroupTopicSerializer::MAX_PAGE - 1));
        $this->assertFalse($page(McpGroupTopicSerializer::MAX_PAGE));
    }

    public function test_the_board_and_the_topic_follow_the_read_access_of_the_screens(): void
    {
        $open = $this->group(TopicReadAccess::Everyone);
        $closed = $this->group(TopicReadAccess::MembersOnly);
        $joinedClosed = $this->group(TopicReadAccess::MembersOnly);
        $viewer = $this->memberOf($joinedClosed);
        $openTopic = $this->topic($open);
        $closedTopic = $this->topic($closed);
        $joinedTopic = $this->topic($joinedClosed);

        Sanctum::actingAs($viewer, [McpAbilities::READ]);

        OpenPneServer::tool(ListTopicsTool::class, ['group_id' => $open->getKey()])->assertOk();
        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => $openTopic->getKey()])->assertOk();
        OpenPneServer::tool(ListTopicsTool::class, ['group_id' => $joinedClosed->getKey()])->assertOk();
        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => $joinedTopic->getKey()])->assertOk();

        // Not a member of a members-only board, and nothing there at all, read the same.
        OpenPneServer::tool(ListTopicsTool::class, ['group_id' => $closed->getKey()])->assertHasErrors(['No such group or topic']);
        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => $closedTopic->getKey()])->assertHasErrors(['No such group or topic']);
        OpenPneServer::tool(ListTopicsTool::class, ['group_id' => 999999])->assertHasErrors(['No such group or topic']);
        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => 999999])->assertHasErrors(['No such group or topic']);
    }

    /** The board screens apply no block filter (OpenPNE 3 neither), so a blocked reader still reads. */
    public function test_a_block_does_not_hide_a_board_topic(): void
    {
        $group = $this->group();
        $author = Member::factory()->create();
        $viewer = Member::factory()->create();
        $topic = $this->topic($group, $author);
        DB::table('member_blocks')->insert(['blocker_id' => $author->getKey(), 'blocked_id' => $viewer->getKey(), 'created_at' => now()]);

        Sanctum::actingAs($viewer, [McpAbilities::READ]);

        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => $topic->getKey()])->assertOk();
    }

    public function test_a_topic_reads_whole_with_its_comments_oldest_first(): void
    {
        $group = $this->group();
        $topic = $this->topic($group, attributes: ['body' => '**bold** text', 'format' => BodyFormat::Markdown]);
        GroupTopicImage::factory()->create(['post_id' => $topic->getKey(), 'file_id' => File::factory()->create(['type' => 'image/png'])->getKey(), 'number' => 1]);
        GroupTopicImage::factory()->create(['post_id' => $topic->getKey(), 'file_id' => File::factory()->create(['type' => 'image/jpeg'])->getKey(), 'number' => 2]);
        GroupTopicImage::factory()->create(['post_id' => $topic->getKey(), 'file_id' => File::factory()->create(['type' => 'application/pdf'])->getKey(), 'number' => 3]);
        // Numbers against id order (docs/internals/group-boards.md, "Comment threads page by id").
        $first = $this->comment($topic, attributes: ['number' => 2, 'body' => 'first']);
        $second = $this->comment($topic, attributes: ['number' => 1, 'body' => 'second']);
        GroupTopicCommentImage::factory()->create(['post_id' => $second->getKey(), 'file_id' => File::factory()->create(['type' => 'image/jpeg'])->getKey()]);
        $withdrawn = $this->comment($topic, attributes: ['number' => 3]);
        $withdrawn->member->delete();
        $topic->member->delete();
        $this->comment($this->topic($this->group(TopicReadAccess::MembersOnly)), attributes: ['body' => 'elsewhere']);

        Sanctum::actingAs(Member::factory()->create(), [McpAbilities::READ]);

        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => $topic->getKey()])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('topic.topicId', $topic->getKey())
                ->where('topic.body', 'bold text')
                ->where('topic.authorId', null)
                ->where('topic.authorName', null)
                ->where('topic.authorIsAi', null)
                ->where('topic.commentCount', 3)
                ->where('topic.imageCount', 2)
                ->where('topic.fileCount', 1)
                ->has('topic.comments', 3)
                ->where('topic.comments.0.id', $first->getKey())
                ->where('topic.comments.0.number', 2)
                ->where('topic.comments.0.body', 'first')
                ->where('topic.comments.1.id', $second->getKey())
                ->where('topic.comments.1.imageCount', 1)
                ->where('topic.comments.1.fileCount', 0)
                ->where('topic.comments.2.authorId', null)
                ->where('topic.comments.2.authorName', null)
                ->where('topic.comments.2.authorIsAi', null)
                ->where('topic.hasMoreComments', false)
                ->where('topic.lastTopicCommentId', $withdrawn->getKey())
                ->etc());
    }

    public function test_a_long_thread_is_read_on_after_a_comment_id(): void
    {
        $topic = $this->topic($this->group());
        $comments = collect(range(1, 21))->map(fn (int $n) => $this->comment($topic, attributes: ['number' => $n]));

        Sanctum::actingAs(Member::factory()->create(), [McpAbilities::READ]);

        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => $topic->getKey()])
            ->assertOk()
            ->assertStructuredContentCount(20, 'topic.comments')
            ->assertStructuredContentPaths([
                'topic.hasMoreComments' => true,
                'topic.lastTopicCommentId' => $comments[19]->getKey(),
            ]);

        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => $topic->getKey(), 'after_topic_comment_id' => $comments[19]->getKey()])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->has('topic.comments', 1)
                ->where('topic.comments.0.id', $comments[20]->getKey())
                ->where('topic.hasMoreComments', false)
                ->etc());

        // Past the end: nothing, and the position handed back unchanged.
        OpenPneServer::tool(ReadTopicTool::class, ['topic_id' => $topic->getKey(), 'after_topic_comment_id' => $comments[20]->getKey() + 100])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->has('topic.comments', 0)
                ->where('topic.lastTopicCommentId', $comments[20]->getKey() + 100)
                ->etc());
    }

    public function test_switching_boards_off_takes_the_tools_away(): void
    {
        $this->assertTrue((new ListTopicsTool)->shouldRegister());

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);
        $this->assertFalse((new ListTopicsTool)->shouldRegister());
        $this->assertFalse((new ReadTopicTool)->shouldRegister());

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, true);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->assertFalse((new ReadTopicTool)->shouldRegister());
    }

    public function test_a_switched_off_tool_cannot_be_called_by_name(): void
    {
        $topic = $this->topic($this->group());
        $token = $this->token(Member::factory()->create(), [McpAbilities::READ]);
        $call = fn () => $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'read-topic', 'arguments' => ['topic_id' => $topic->getKey()]],
        ], ['Authorization' => 'Bearer '.$token]);

        $call()->assertOk()->assertJsonPath('result.structuredContent.topic.title', $topic->name);
        $this->freshRequestState();

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTopicEnabled, false);
        $call()
            ->assertStatus(400)
            ->assertJsonPath('error.message', 'Tool [read-topic] not found.')
            ->assertJsonMissingPath('result')
            ->assertDontSee($topic->name);
    }
}
