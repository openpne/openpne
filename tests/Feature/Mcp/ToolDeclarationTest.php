<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Reactions\ReactionVocabulary;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\AddTalkReactionTool;
use App\Mcp\Tools\ListConversationsTool;
use App\Mcp\Tools\ListDiariesTool;
use App\Mcp\Tools\ListDiaryCommentsTool;
use App\Mcp\Tools\ListEventsTool;
use App\Mcp\Tools\ListTalkRoomsTool;
use App\Mcp\Tools\ListTimelinePostsTool;
use App\Mcp\Tools\ListTopicCommentsTool;
use App\Mcp\Tools\ListTopicsTool;
use App\Mcp\Tools\McpTool;
use App\Mcp\Tools\PostDiaryCommentTool;
use App\Mcp\Tools\PostDiaryTool;
use App\Mcp\Tools\PostTalkMessageTool;
use App\Mcp\Tools\ReadDiaryImagesTool;
use App\Mcp\Tools\ReadDiaryTool;
use App\Mcp\Tools\ReadDirectMessageImagesTool;
use App\Mcp\Tools\ReadDirectMessagesTool;
use App\Mcp\Tools\ReadEventImagesTool;
use App\Mcp\Tools\ReadEventTool;
use App\Mcp\Tools\ReadMemberProfileTool;
use App\Mcp\Tools\ReadPollTool;
use App\Mcp\Tools\ReadTalkMessageImagesTool;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Mcp\Tools\ReadTimelinePostImagesTool;
use App\Mcp\Tools\ReadTimelinePostTool;
use App\Mcp\Tools\ReadTopicImagesTool;
use App\Mcp\Tools\ReadTopicTool;
use App\Mcp\Tools\RemoveTalkReactionTool;
use App\Mcp\Tools\SendDirectMessageTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Visibility;
use Closure;
use Laravel\Sanctum\Sanctum;

class ToolDeclarationTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::DirectMessage, Feature::Reactions, Feature::Polls, Feature::GroupEvent] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
    }

    /** @return array<string, McpTool> keyed by tool name */
    private function tools(): array
    {
        $tools = [];
        foreach (OpenPneServer::TOOLS as $class) {
            $tool = app($class);
            $tools[$tool->name()] = $tool;
        }

        return $tools;
    }

    public function test_the_read_only_hint_marks_exactly_the_tools_that_do_not_declare_a_write(): void
    {
        foreach ($this->tools() as $name => $tool) {
            $this->assertSame(! $tool->writes(), $tool->toArray()['annotations']['readOnlyHint'] ?? false, $name);
        }
    }

    public function test_a_read_only_token_is_refused_by_exactly_the_tools_that_declare_a_write(): void
    {
        Sanctum::actingAs(Member::factory()->create(), [McpAbilities::READ]);

        foreach ($this->tools() as $tool) {
            $answer = OpenPneServer::tool($tool, []);

            $tool->writes()
                ? $answer->assertHasErrors(['This token may only read.'])
                : $answer->assertDontSee('This token may only read.');
        }
    }

    public function test_tools_list_drops_a_tool_exactly_when_one_of_its_units_or_their_parents_is_off(): void
    {
        $token = $this->token(Member::factory()->create());
        $listed = fn (): array => collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$token])
            ->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();

        $all = $this->tools();
        $this->assertSame(collect(array_keys($all))->sort()->values()->all(), $listed());

        $units = collect($all)->flatMap(fn (McpTool $tool): array => $tool->features())
            ->flatMap(function (Feature $feature): array {
                for ($chain = []; $feature !== null; $feature = $feature->parent()) {
                    $chain[] = $feature;
                }

                return $chain;
            })->unique(fn (Feature $feature): string => $feature->value);

        $this->assertNotEmpty($units);

        foreach ($units as $off) {
            $this->freshRequestState();
            $this->setSnsSetting($off->settingKey(), false);

            $expected = collect($all)->reject(fn (McpTool $tool): bool => collect($tool->features())->contains(function (Feature $feature) use ($off): bool {
                for (; $feature !== null; $feature = $feature->parent()) {
                    if ($feature === $off) {
                        return true;
                    }
                }

                return false;
            }))->keys()->sort()->values()->all();

            $this->assertSame($expected, $listed(), $off->value);
            $this->assertNotSame(count($all), count($expected), $off->value);

            $this->setSnsSetting($off->settingKey(), true);
        }
    }

    public function test_the_reaction_tools_go_with_group_talk_even_while_reactions_stay_on(): void
    {
        $this->setSnsSetting(Feature::GroupTalk->settingKey(), false);
        $token = $this->token(Member::factory()->create());

        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertDontSee('add-talk-reaction')
            ->assertDontSee('remove-talk-reaction');
    }

    public function test_every_tool_that_declares_an_output_schema_has_a_case_below(): void
    {
        $declaring = collect($this->tools())
            ->filter(fn (McpTool $tool): bool => isset($tool->toArray()['outputSchema']))
            ->map(fn (McpTool $tool): string => $tool::class)
            ->sort()->values()->all();

        $this->assertSame($declaring, collect(array_keys($this->cases()))->sort()->values()->all());
    }

    /** The answer itself is checked against the declaration by McpTestCase on every call. */
    public function test_each_tool_answers_a_call_as_it_declares(): void
    {
        $me = Member::factory()->create();
        $other = Member::factory()->create();
        $group = $this->group();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $me->getKey()]);
        $message = $this->say($group, $other, 'Hello room');
        CreatePoll::in($message, new PollDraft('Which day?', ['Sat', 'Sun']));
        $poll = Poll::query()->sole();
        $diary = Diary::factory()->create(['member_id' => $other->getKey(), 'visibility' => Visibility::Members]);
        DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'created_at' => now()->subMinutes(5)]);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey()]);
        GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'created_at' => now()->subMinutes(5)]);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'open_date' => today()->addWeek()]);
        $event->participants()->attach($other);
        GroupEventComment::factory()->create(['group_event_id' => $event->getKey()]);
        $timelinePost = TimelinePost::factory()->create(['member_id' => $other->getKey(), 'visibility' => Visibility::Members]);
        TimelinePost::factory()->create(['in_reply_to_id' => $timelinePost->getKey(), 'visibility' => Visibility::Members]);
        $dm = DirectMessage::factory()->create(['sender_id' => $other->getKey(), 'body' => 'Hi', 'subject' => null]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $dm->getKey(), 'recipient_id' => $me->getKey()]);

        Sanctum::actingAs($me, [McpAbilities::READ, McpAbilities::WRITE]);

        foreach ($this->cases() as $class => $arguments) {
            OpenPneServer::tool($class, $arguments(compact('group', 'message', 'poll', 'diary', 'topic', 'event', 'timelinePost', 'other', 'dm')))
                ->assertHasNoErrors();
        }
    }

    /** @return array<class-string<McpTool>, Closure(array<string, mixed>): array<string, mixed>> */
    private function cases(): array
    {
        $emoji = ReactionVocabulary::all()[0];

        return [
            ListTalkRoomsTool::class => fn (array $f): array => [],
            ReadTalkMessagesTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey()],
            ReadTalkMessageImagesTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey(), 'message_id' => $f['message']->getKey()],
            PostTalkMessageTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey(), 'body' => 'Answer', 'reply_to_message_id' => $f['message']->getKey()],
            AddTalkReactionTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey(), 'message_id' => $f['message']->getKey(), 'emoji' => $emoji],
            RemoveTalkReactionTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey(), 'message_id' => $f['message']->getKey(), 'emoji' => $emoji],
            ListConversationsTool::class => fn (array $f): array => [],
            ReadDirectMessagesTool::class => fn (array $f): array => ['member_id' => $f['other']->getKey()],
            ReadDirectMessageImagesTool::class => fn (array $f): array => ['member_id' => $f['other']->getKey(), 'message_id' => $f['dm']->getKey()],
            SendDirectMessageTool::class => fn (array $f): array => ['member_id' => $f['other']->getKey(), 'body' => 'Reply'],
            ListDiariesTool::class => fn (array $f): array => [],
            ReadDiaryTool::class => fn (array $f): array => ['diary_id' => $f['diary']->getKey()],
            ReadDiaryImagesTool::class => fn (array $f): array => ['diary_id' => $f['diary']->getKey()],
            ListDiaryCommentsTool::class => fn (array $f): array => [],
            PostDiaryTool::class => fn (array $f): array => ['title' => 'Title', 'body' => 'Body'],
            PostDiaryCommentTool::class => fn (array $f): array => ['diary_id' => $f['diary']->getKey(), 'body' => 'Comment'],
            ListTimelinePostsTool::class => fn (array $f): array => [],
            ReadTimelinePostTool::class => fn (array $f): array => ['timeline_post_id' => $f['timelinePost']->getKey()],
            ReadTimelinePostImagesTool::class => fn (array $f): array => ['timeline_post_id' => $f['timelinePost']->getKey()],
            ListTopicsTool::class => fn (array $f): array => [],
            ReadTopicTool::class => fn (array $f): array => ['topic_id' => $f['topic']->getKey()],
            ReadTopicImagesTool::class => fn (array $f): array => ['topic_id' => $f['topic']->getKey()],
            ListTopicCommentsTool::class => fn (array $f): array => [],
            ListEventsTool::class => fn (array $f): array => [],
            ReadEventTool::class => fn (array $f): array => ['event_id' => $f['event']->getKey()],
            ReadEventImagesTool::class => fn (array $f): array => ['event_id' => $f['event']->getKey()],
            ReadPollTool::class => fn (array $f): array => ['poll_id' => $f['poll']->getKey()],
            ReadMemberProfileTool::class => fn (array $f): array => [],
        ];
    }
}
