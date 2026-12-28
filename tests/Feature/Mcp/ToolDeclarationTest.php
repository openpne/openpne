<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Reactions\ReactionVocabulary;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\AddCalendarEntryTool;
use App\Mcp\Tools\AddReactionTool;
use App\Mcp\Tools\AddTalkReactionTool;
use App\Mcp\Tools\AddTodosTool;
use App\Mcp\Tools\DeleteCalendarEntryTool;
use App\Mcp\Tools\DeleteTodoTool;
use App\Mcp\Tools\EditCalendarEntryTool;
use App\Mcp\Tools\EditEventTool;
use App\Mcp\Tools\EditPostTool;
use App\Mcp\Tools\EditTodoTool;
use App\Mcp\Tools\ListCalendarEntriesTool;
use App\Mcp\Tools\ListConversationsTool;
use App\Mcp\Tools\ListDiariesTool;
use App\Mcp\Tools\ListDiaryCommentsTool;
use App\Mcp\Tools\ListEventsTool;
use App\Mcp\Tools\ListGroupsTool;
use App\Mcp\Tools\ListMemberDiariesTool;
use App\Mcp\Tools\ListMembersTool;
use App\Mcp\Tools\ListNotificationsTool;
use App\Mcp\Tools\ListPollsTool;
use App\Mcp\Tools\ListProposalsTool;
use App\Mcp\Tools\ListSettingsTool;
use App\Mcp\Tools\ListStickersTool;
use App\Mcp\Tools\ListTalkRoomsTool;
use App\Mcp\Tools\ListTimelinePostsTool;
use App\Mcp\Tools\ListTodosTool;
use App\Mcp\Tools\ListTopicCommentsTool;
use App\Mcp\Tools\ListTopicsTool;
use App\Mcp\Tools\MarkNotificationsReadTool;
use App\Mcp\Tools\McpTool;
use App\Mcp\Tools\PostCommentTool;
use App\Mcp\Tools\PostDiaryCommentTool;
use App\Mcp\Tools\PostDiaryTool;
use App\Mcp\Tools\PostEventTool;
use App\Mcp\Tools\PostPollTool;
use App\Mcp\Tools\PostTalkMessageTool;
use App\Mcp\Tools\PostTimelinePostTool;
use App\Mcp\Tools\PostTopicTool;
use App\Mcp\Tools\ProposePostDeletionTool;
use App\Mcp\Tools\ProposeSettingChangeTool;
use App\Mcp\Tools\ProposeStoppingLoginTool;
use App\Mcp\Tools\ReadCalendarEntryTool;
use App\Mcp\Tools\ReadDiaryImagesTool;
use App\Mcp\Tools\ReadDiaryTool;
use App\Mcp\Tools\ReadDirectMessageImagesTool;
use App\Mcp\Tools\ReadDirectMessagesTool;
use App\Mcp\Tools\ReadEventImagesTool;
use App\Mcp\Tools\ReadEventTool;
use App\Mcp\Tools\ReadFrontPageTool;
use App\Mcp\Tools\ReadGroupTool;
use App\Mcp\Tools\ReadHowToTool;
use App\Mcp\Tools\ReadMemberProfileTool;
use App\Mcp\Tools\ReadPollTool;
use App\Mcp\Tools\ReadPostSourceTool;
use App\Mcp\Tools\ReadTalkMessageImagesTool;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Mcp\Tools\ReadTimelinePostImagesTool;
use App\Mcp\Tools\ReadTimelinePostTool;
use App\Mcp\Tools\ReadTopicImagesTool;
use App\Mcp\Tools\ReadTopicTool;
use App\Mcp\Tools\RemoveReactionTool;
use App\Mcp\Tools\RemoveTalkReactionTool;
use App\Mcp\Tools\SearchTool;
use App\Mcp\Tools\SendDirectMessageTool;
use App\Mcp\Tools\SendStickerTool;
use App\Mcp\Tools\SetEventNonMemberTool;
use App\Mcp\Tools\SetEventParticipationTool;
use App\Mcp\Tools\SkipCalendarDayTool;
use App\Mcp\Tools\VoteInPollTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\Feature;
use App\Support\Visibility;
use Closure;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Sanctum\Sanctum;
use ReflectionClass;

class ToolDeclarationTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.throttle.mcp' => 0]);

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

    /** For an AI account an administrator lets propose; ProposalToolsTest has who is offered them. */
    private const PROPOSING = ['propose-post-deletion', 'propose-stopping-login', 'list-settings', 'propose-setting-change', 'list-proposals'];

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
            if ($tool->asMember()) {
                continue;
            }
            $answer = OpenPneServer::tool($tool, []);

            $tool->writes()
                ? $answer->assertHasErrors(['This token may only read.'])
                : $answer->assertDontSee('This token may only read.');
        }
    }

    /** A client that does not follow the cursor loses what is past the first page. */
    public function test_every_tool_fits_on_the_first_page(): void
    {
        $page = (new ReflectionClass(OpenPneServer::class))->getDefaultProperties();

        $this->assertLessThanOrEqual(min($page['defaultPaginationLength'], $page['maxPaginationLength']), count(OpenPneServer::TOOLS));
        $this->assertSame($page['defaultPaginationLength'], $page['maxPaginationLength']);
    }

    /**
     * What an AI reads before its first word, in every conversation: a model on a person's own computer takes minutes over it
     * (docs/internals/mcp.md, "How much the tools weigh"). Over it, shorten something before you raise it.
     */
    private const MOST_CHARACTERS_READ_FIRST = 65_500;

    public function test_what_an_ai_reads_before_its_first_word_stays_short(): void
    {
        $tools = array_map(static fn (McpTool $tool): int => mb_strlen($tool->name().$tool->description()
            .json_encode($tool->toArray()['inputSchema'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), array_diff_key($this->tools(), array_flip(self::PROPOSING)));
        arsort($tools);
        $instructions = (new ReflectionClass(OpenPneServer::class))->getAttributes(Instructions::class)[0]->newInstance()->value;

        $this->assertLessThanOrEqual(self::MOST_CHARACTERS_READ_FIRST, array_sum($tools) + mb_strlen($instructions), 'The longest: '.json_encode(array_slice($tools, 0, 10)));
    }

    /** The tools of 4.0.0-alpha.5, the last release whose tokens lack `mcp:member`, for good: a tool added since then needs that ability. */
    private const BEFORE_MEMBER = [
        'add-talk-reaction', 'list-conversations', 'list-diaries', 'list-diary-comments', 'list-events', 'list-talk-rooms',
        'list-topic-comments', 'list-topics', 'mark-direct-messages-read', 'mark-talk-read', 'post-diary', 'post-diary-comment',
        'post-talk-message', 'read-diary', 'read-diary-images', 'read-direct-messages', 'read-event', 'read-member-profile',
        'read-poll', 'read-talk-message-images', 'read-talk-messages', 'read-topic', 'remove-talk-reaction',
        'send-direct-message',
    ];

    public function test_a_token_is_offered_what_its_abilities_were_granted_for(): void
    {
        $member = Member::factory()->create();
        $offered = function (array $abilities) use ($member): array {
            $this->freshRequestState();

            return collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$this->token($member, $abilities)])
                ->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();
        };
        $since = collect($this->tools())->except([...self::BEFORE_MEMBER, ...self::PROPOSING]);

        $this->assertSame(self::BEFORE_MEMBER, $offered([McpAbilities::READ, McpAbilities::WRITE]));
        $this->assertSame(self::BEFORE_MEMBER, $offered([McpAbilities::READ]));
        $this->assertSame(collect(self::BEFORE_MEMBER)->concat($since->keys())->sort()->values()->all(), $offered(McpAbilities::granted(readOnly: false)));
        $this->assertSame(
            collect(self::BEFORE_MEMBER)->concat($since->reject(fn (McpTool $tool): bool => $tool->writes())->keys())->sort()->values()->all(),
            $offered(McpAbilities::granted(readOnly: true)),
        );
    }

    /** A tool added here gives an AI that was let see no post whatever it answers. */
    private const WITH_SETTINGS_ONLY = ['list-proposals', 'list-settings', 'propose-setting-change'];

    public function test_a_token_for_the_settings_alone_is_offered_nothing_else(): void
    {
        $this->assertSame(self::WITH_SETTINGS_ONLY, collect($this->tools())->filter(fn (McpTool $tool): bool => $tool->withSettingsOnly())->keys()->sort()->values()->all());

        $aiAccount = Member::factory()->aiAccount()->create();
        // Every leave there is, and what an account has of its own.
        $aiAccount->forceFill(['proposes_since' => now(), 'proposes_settings_since' => now()])->save();
        $token = ['Authorization' => 'Bearer '.$this->token($aiAccount, McpAbilities::settingsOnly())];

        $this->assertSame(self::WITH_SETTINGS_ONLY, collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $token)->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all());
        foreach (array_diff(array_keys($this->tools()), self::WITH_SETTINGS_ONLY) as $name) {
            $this->freshRequestState();
            $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => []]], $token)
                ->assertJsonPath('error.message', "Tool [{$name}] not found.");
        }
    }

    public function test_an_ai_account_is_not_offered_what_only_a_person_answers_for(): void
    {
        $names = fn (Member $member): array => collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$this->token($member)])
            ->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();
        $person = $names(Member::factory()->create());
        $this->freshRequestState();
        $aiAccount = Member::factory()->aiAccount()->create();

        $this->assertSame(['set-event-participation', 'vote-in-poll'], array_values(array_diff($person, $names($aiAccount))));

        $this->freshRequestState();
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'vote-in-poll', 'arguments' => []]], ['Authorization' => 'Bearer '.$this->token($aiAccount)])
            ->assertJsonPath('error.message', 'Tool [vote-in-poll] not found.');
    }

    public function test_a_tool_that_is_not_offered_cannot_be_called_by_its_name(): void
    {
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $call = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'add-reaction',
            'arguments' => ['post_type' => 'diary', 'post_id' => $diary->getKey(), 'emoji' => ReactionVocabulary::LIKE],
        ]];
        $member = Member::factory()->create();

        foreach ([[McpAbilities::READ, McpAbilities::WRITE], McpAbilities::granted(readOnly: true)] as $abilities) {
            $this->freshRequestState();
            $this->postJson('/mcp', $call, ['Authorization' => 'Bearer '.$this->token($member, $abilities)])->assertJsonPath('error.message', 'Tool [add-reaction] not found.');
        }
        $this->assertDatabaseCount('reactions', 0);

        $this->freshRequestState();
        $this->postJson('/mcp', $call, ['Authorization' => 'Bearer '.$this->token($member)])->assertJsonPath('result.isError', false);
        $this->assertDatabaseCount('reactions', 1);
    }

    public function test_tools_list_drops_a_tool_exactly_when_one_of_its_units_or_their_parents_is_off(): void
    {
        $token = $this->token(Member::factory()->create());
        $listed = fn (): array => collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$token])
            ->assertOk()->json('result.tools'))->pluck('name')->sort()->values()->all();

        $all = collect($this->tools())->except(self::PROPOSING)->all();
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
            ->assertDontSee('"name":"add-talk-reaction"', false)
            ->assertDontSee('"name":"remove-talk-reaction"', false);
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

        $mine = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $me->getKey(), 'open_date' => today()->addWeek()]);
        $own = $this->say($group, $me, 'Mine');
        $weekly = fn (): GroupCalendarEntry => GroupCalendarEntry::factory()->create(['group_id' => $group->getKey(), 'start_date' => '2026-05-05', 'end_date' => '2026-05-05', 'repeats' => 'week']);
        [$entry, $doomed] = [$weekly(), $weekly()];
        $list = TodoList::factory()->create(['group_id' => $group->getKey()]);
        [$todo, $dropped] = Todo::factory()->count(2)->create(['todo_list_id' => $list->getKey()])->all();

        $proposer = Member::factory()->aiAccount()->create();
        $proposer->forceFill(['proposes_since' => now(), 'proposes_settings_since' => now()])->save();

        foreach ($this->cases() as $class => $arguments) {
            Sanctum::actingAs(in_array(app($class)->name(), self::PROPOSING, true) ? $proposer : $me, McpAbilities::granted(readOnly: false));
            OpenPneServer::tool($class, $arguments(compact('group', 'message', 'poll', 'diary', 'topic', 'event', 'timelinePost', 'other', 'dm', 'own', 'mine', 'entry', 'doomed', 'todo', 'dropped')))
                ->assertHasNoErrors();
        }
    }

    /** @return array<class-string<McpTool>, Closure(array<string, mixed>): array<string, mixed>> */
    private function cases(): array
    {
        $emoji = ReactionVocabulary::all()[0];
        $topic = fn (array $f): array => ['post_type' => 'topic', 'post_id' => $f['topic']->getKey()];
        $own = fn (array $f): array => ['post_type' => 'talk-message', 'post_id' => $f['own']->getKey()];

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
            ListMemberDiariesTool::class => fn (array $f): array => [],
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
            ListGroupsTool::class => fn (array $f): array => [],
            ReadFrontPageTool::class => fn (array $f): array => [],
            ReadGroupTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey()],
            ListMembersTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey()],
            ReadEventTool::class => fn (array $f): array => ['event_id' => $f['event']->getKey()],
            ReadEventImagesTool::class => fn (array $f): array => ['event_id' => $f['event']->getKey()],
            ListPollsTool::class => fn (array $f): array => [],
            ReadPollTool::class => fn (array $f): array => ['poll_id' => $f['poll']->getKey()],
            ReadMemberProfileTool::class => fn (array $f): array => [],
            AddReactionTool::class => fn (array $f): array => [...$topic($f), 'emoji' => $emoji],
            RemoveReactionTool::class => fn (array $f): array => [...$topic($f), 'emoji' => $emoji],
            PostCommentTool::class => fn (array $f): array => [...$topic($f), 'body' => 'Comment'],
            ListStickersTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey()],
            SendStickerTool::class => fn (array $f): array => ['to' => 'topic', 'to_id' => $f['topic']->getKey(), 'words' => 'Thanks', 'look' => 'pop'],
            ReadPostSourceTool::class => $own,
            PostTimelinePostTool::class => fn (array $f): array => ['body' => 'Post'],
            PostTopicTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey(), 'title' => 'Title', 'body' => 'Body'],
            PostEventTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey(), 'title' => 'Title', 'body' => 'Body', 'date' => today()->addWeek()->format('Y-m-d'), 'place' => 'Hall'],
            EditEventTool::class => fn (array $f): array => ['event_id' => $f['mine']->getKey(), 'place' => 'Hall'],
            SetEventNonMemberTool::class => fn (array $f): array => ['event_id' => $f['mine']->getKey(), 'name' => 'Toshi', 'participating' => true],
            SetEventParticipationTool::class => fn (array $f): array => ['event_id' => $f['event']->getKey(), 'participating' => true],
            ListCalendarEntriesTool::class => fn (array $f): array => ['from' => '2026-05-01'],
            ReadCalendarEntryTool::class => fn (array $f): array => ['entry_id' => $f['entry']->getKey()],
            AddCalendarEntryTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey(), 'title' => 'Practice', 'date' => '2026-05-12'],
            EditCalendarEntryTool::class => fn (array $f): array => ['entry_id' => $f['entry']->getKey(), 'place' => 'Hall'],
            SkipCalendarDayTool::class => fn (array $f): array => ['entry_id' => $f['entry']->getKey(), 'day' => '2026-05-12'],
            DeleteCalendarEntryTool::class => fn (array $f): array => ['entry_id' => $f['doomed']->getKey()],
            ListTodosTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey()],
            AddTodosTool::class => fn (array $f): array => ['group_id' => $f['group']->getKey(), 'todos' => [['title' => 'Book the hall', 'due' => '2027-01-09']]],
            EditTodoTool::class => fn (array $f): array => ['todo_id' => $f['todo']->getKey(), 'done' => true],
            DeleteTodoTool::class => fn (array $f): array => ['todo_id' => $f['dropped']->getKey()],
            PostPollTool::class => fn (array $f): array => ['to' => 'talk-room', 'to_id' => $f['group']->getKey(), 'question' => 'Go on?', 'options' => ['Yes', 'No']],
            VoteInPollTool::class => fn (array $f): array => ['poll_id' => $f['poll']->getKey(), 'option_id' => $f['poll']->options->first()->getKey()],
            SearchTool::class => fn (array $f): array => ['kind' => 'timeline', 'keyword' => 'e'],
            ReadHowToTool::class => fn (array $f): array => ['topic' => 'block'],
            ListNotificationsTool::class => fn (array $f): array => [],
            MarkNotificationsReadTool::class => fn (array $f): array => ['all' => true],
            EditPostTool::class => fn (array $f): array => [...$own($f), 'body' => 'Changed'],
            ProposePostDeletionTool::class => fn (array $f): array => [...$topic($f), 'category' => 'spam', 'explanation' => 'Only sells.'],
            ProposeStoppingLoginTool::class => fn (array $f): array => [
                'member_id' => $f['other']->getKey(), 'posts' => [['post_type' => 'diary', 'post_id' => $f['diary']->getKey()]], 'category' => 'spam', 'explanation' => 'Only sells.',
            ],
            ListProposalsTool::class => fn (array $f): array => [],
            ListSettingsTool::class => static fn (): array => [],
            ProposeSettingChangeTool::class => static fn (): array => ['key' => 'sns_title', 'value' => 'Another title', 'explanation' => 'Asked for'],
        ];
    }
}
