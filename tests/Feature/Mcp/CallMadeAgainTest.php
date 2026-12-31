<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Features\Reactions\ReactionVocabulary;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\McpTool;
use App\Mcp\WrittenOnce;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\McpWrite;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\Feature;
use App\Support\SentOnce;
use App\Support\SnsSettingKey;
use Closure;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * An answer lost on the way leaves the caller with nothing but to call again (docs/internals/mcp.md, "Written once").
 * Every tool that writes is called twice here, and stopped at each of its writes and called again.
 */
class CallMadeAgainTest extends McpTestCase
{
    private Group $group;

    private Member $me;

    private Member $other;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.throttle.mcp' => 0, 'openpne.throttle.posting' => 0, 'openpne.throttle.direct_message' => 0, 'openpne.throttle.reaction' => 0]);
        foreach ([Feature::DirectMessage, Feature::Reactions, Feature::Polls, Feature::GroupEvent, Feature::Timeline, Feature::GroupCalendar, Feature::GroupTodo, Feature::Stickers] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->travelTo('2027-01-04 03:00:00');
        $this->group = $this->group();
        $this->me = $this->memberOf($this->group);
        $this->other = $this->memberOf($this->group);
    }

    /** Each call by the tool's name: the arguments, made from the fixture. A case more has its name after a colon. */
    private function arguments(string $case): array
    {
        $group = $this->group->getKey();
        $diary = fn (): Diary => Diary::factory()->create(['member_id' => $this->me->getKey()]);
        $topic = fn (): GroupTopic => GroupTopic::factory()->create(['group_id' => $group, 'member_id' => $this->me->getKey()]);
        $event = fn (): GroupEvent => GroupEvent::factory()->create(['group_id' => $group, 'member_id' => $this->me->getKey(), 'open_date' => '2027-02-01', 'application_deadline' => null, 'capacity' => null]);
        $timeline = fn (): TimelinePost => TimelinePost::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => 1]);
        $entry = fn (array $of = []): GroupCalendarEntry => GroupCalendarEntry::factory()->create(['group_id' => $group, 'member_id' => $this->me->getKey(), 'start_date' => '2027-01-05', 'end_date' => '2027-01-05', ...$of]);
        $todo = fn (): Todo => Todo::factory()->create(['todo_list_id' => TodoList::factory()->create(['group_id' => $group])->getKey()]);
        $sent = function (): DirectMessage {
            $message = DirectMessage::factory()->create(['sender_id' => $this->other->getKey()]);
            DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $this->me->getKey()]);

            return $message;
        };
        $poll = function (): Poll {
            CreatePoll::in($this->say($this->group, $this->other, 'Which?'), new PollDraft('Which?', ['a', 'b']));

            return Poll::query()->sole();
        };
        $proposing = fn (array $arguments): array => tap($arguments, function (): void {
            $this->me = tap(Member::factory()->aiAccount()->create())->forceFill(['proposes_since' => now(), 'proposes_settings_since' => now()]);
            $this->me->save();
        });

        return match ($case) {
            'post-talk-message' => ['group_id' => $group, 'body' => 'ok', 'reply_to_message_id' => $this->say($this->group, $this->other, 'Shall we?')->getKey()],
            'post-diary' => ['title' => 'T', 'body' => 'B', 'visibility' => 'members'],
            'post-diary-comment' => ['diary_id' => $diary()->getKey(), 'body' => 'c'],
            'post-comment' => ['post_type' => 'topic', 'post_id' => $topic()->getKey(), 'body' => 'c'],
            'post-comment: an event' => ['post_type' => 'event', 'post_id' => $event()->getKey(), 'body' => 'c'],
            'post-comment: the timeline' => ['post_type' => 'timeline-post', 'post_id' => $timeline()->getKey(), 'body' => 'c'],
            'post-timeline-post' => ['body' => 'hello', 'visibility' => 'members'],
            'post-topic' => ['group_id' => $group, 'title' => 'T', 'body' => 'B'],
            'post-event' => ['group_id' => $group, 'title' => 'T', 'body' => 'B', 'date' => '2027-02-01', 'place' => 'Park', 'slots' => [['name' => 'a'], ['name' => 'b']]],
            'post-poll' => ['to' => 'talk-room', 'to_id' => $group, 'question' => 'Which?', 'options' => ['a', 'b']],
            'send-direct-message' => ['member_id' => $this->other->getKey(), 'body' => 'hi'],
            'send-sticker' => ['to' => 'talk-room', 'to_id' => $group, 'words' => 'Thanks', 'look' => 'pop'],
            'send-sticker: a direct message' => ['to' => 'direct-message', 'to_id' => $this->other->getKey(), 'words' => 'Thanks', 'look' => 'pop'],
            'add-calendar-entry' => ['group_id' => $group, 'title' => 'Camp', 'date' => '2027-01-05'],
            'add-calendar-entry: my own' => ['title' => 'Dentist', 'date' => '2027-01-05'],
            'add-calendar-entry: from a message' => ['group_id' => $group, 'title' => 'Camp', 'date' => '2027-01-05', 'talk_message_id' => $this->say($this->group, $this->other, 'On the 5th')->getKey()],
            'add-todos' => ['group_id' => $group, 'todos' => [['title' => 'Hall'], ['title' => 'Food']]],
            'add-todos: my own' => ['todos' => [['title' => 'Dentist']]],
            'add-todos: from a message' => ['group_id' => $group, 'todos' => [['title' => 'Hall']], 'talk_message_id' => $this->say($this->group, $this->other, 'Book it')->getKey()],
            'edit-todo' => ['todo_id' => $todo()->getKey(), 'done' => true, 'title' => 'New'],
            'delete-todo' => ['todo_id' => $todo()->getKey()],
            'mark-talk-read' => ['group_id' => $group, 'message_id' => $this->say($this->group, $this->other, 'x')->getKey()],
            'add-talk-reaction', 'remove-talk-reaction' => ['group_id' => $group, 'message_id' => $this->say($this->group, $this->other, 'x')->getKey(), 'emoji' => ReactionVocabulary::offered()[0]['emoji']],
            'mark-direct-messages-read' => ['member_id' => $this->other->getKey(), 'message_id' => $sent()->getKey()],
            'add-reaction', 'remove-reaction' => ['post_type' => 'diary', 'post_id' => Diary::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => 1])->getKey(), 'emoji' => ReactionVocabulary::offered()[0]['emoji']],
            'edit-post' => ['post_type' => 'topic', 'post_id' => $topic()->getKey(), 'title' => 'New', 'body' => 'New'],
            'edit-event' => ['event_id' => $event()->getKey(), 'place' => 'Hall', 'date' => '2027-02-02'],
            'set-event-participation' => ['event_id' => $event()->getKey(), 'participating' => true],
            'set-event-non-member' => ['event_id' => $event()->getKey(), 'name' => 'Grandma', 'participating' => true],
            'edit-calendar-entry' => ['entry_id' => $entry()->getKey(), 'title' => 'New'],
            'edit-calendar-entry: one day' => ['entry_id' => $entry(['repeats' => 'week'])->getKey(), 'only_day' => '2027-01-12', 'title' => 'New'],
            'skip-calendar-day' => ['entry_id' => $entry(['repeats' => 'week'])->getKey(), 'day' => '2027-01-12'],
            'delete-calendar-entry' => ['entry_id' => $entry()->getKey()],
            'vote-in-poll' => ['poll_id' => ($made = $poll())->getKey(), 'option_id' => $made->options()->value('id')],
            'mark-notifications-read' => ['all' => true],
            'propose-post-deletion' => $proposing(['post_type' => 'diary', 'post_id' => Diary::factory()->create(['visibility' => 1])->getKey(), 'category' => 'spam', 'explanation' => 'Sells.']),
            'propose-stopping-login' => $proposing(['member_id' => ($spam = Diary::factory()->create(['visibility' => 1]))->member_id, 'posts' => [['post_type' => 'diary', 'post_id' => $spam->getKey()]], 'category' => 'spam', 'explanation' => 'Sells.']),
            'propose-setting-change' => $proposing(['key' => 'sns_name', 'value' => 'New name', 'explanation' => 'Shorter.']),
        };
    }

    /** @return array<string, array{string}> */
    public static function cases(): array
    {
        $cases = [
            'post-talk-message', 'post-diary', 'post-diary-comment', 'post-comment', 'post-comment: an event', 'post-comment: the timeline',
            'post-timeline-post', 'post-topic', 'post-event', 'post-poll', 'send-direct-message', 'send-sticker', 'send-sticker: a direct message',
            'add-calendar-entry', 'add-calendar-entry: my own', 'add-calendar-entry: from a message', 'add-todos', 'add-todos: my own', 'add-todos: from a message', 'edit-todo', 'delete-todo', 'mark-talk-read', 'add-talk-reaction',
            'remove-talk-reaction', 'mark-direct-messages-read', 'add-reaction', 'remove-reaction', 'edit-post', 'edit-event',
            'set-event-participation', 'set-event-non-member', 'edit-calendar-entry', 'edit-calendar-entry: one day', 'skip-calendar-day',
            'delete-calendar-entry', 'vote-in-poll', 'mark-notifications-read', 'propose-post-deletion', 'propose-stopping-login', 'propose-setting-change',
        ];

        return array_combine($cases, array_map(static fn (string $case): array => [$case], $cases));
    }

    public function test_every_tool_that_writes_is_tried_here(): void
    {
        $writes = collect(OpenPneServer::TOOLS)->map(fn (string $class): McpTool => app($class))->filter(fn (McpTool $tool): bool => $tool->writes())->map(fn (McpTool $tool): string => $tool->name());

        $this->assertEqualsCanonicalizing($writes->values()->all(), array_values(array_unique(array_map(self::tool(...), array_keys(self::cases())))));
    }

    #[DataProvider('cases')]
    public function test_a_call_made_again_leaves_what_one_call_leaves(string $case): void
    {
        $arguments = $this->arguments($case);
        if (str_starts_with($case, 'remove-')) {
            $this->ask('add-'.substr($case, 7), $arguments)->assertJsonPath('result.isError', false);
        }
        $before = $this->rows();
        $first = $this->ask(self::tool($case), $arguments);
        $this->assertFalse($first->json('result.isError'), (string) $first->json('result.content.0.text'));
        $once = $this->rows();
        if (! str_starts_with($case, 'mark-')) {
            $this->assertNotSame($before, $once);
        }

        $this->travel(40)->seconds();
        $this->ask(self::tool($case), $arguments);
        $this->assertSame($once, $this->rows());
    }

    /** Stopped before each write and after each commit: what a killed process or a lost database leaves. */
    #[DataProvider('cases')]
    public function test_a_call_stopped_anywhere_and_made_again_leaves_what_one_call_leaves(string $case): void
    {
        $arguments = $this->arguments($case);
        $tool = self::tool($case);
        if (str_starts_with($case, 'remove-')) {
            $this->ask('add-'.substr($case, 7), $arguments);
        }

        for ($stopAt = 0; ; $stopAt++) {
            DB::beginTransaction();
            $stopped = $this->stoppedAt($stopAt, function () use ($tool, $arguments, &$answer): void {
                $answer = $this->ask($tool, $arguments);
            });
            $stopped ? $this->ask($tool, $arguments) : null;
            // A notice goes out after the commit, so that a stop between the two loses it.
            $results[$stopAt] = array_diff_key($this->rows(), ['notifications' => true, 'jobs' => true]);
            DB::rollBack();
            if (! $stopped) {
                $this->assertFalse($answer->json('result.isError'), (string) $answer->json('result.content.0.text'));
                break;
            }
        }

        foreach ($results as $stopAt => $rows) {
            $this->assertSame(end($results), $rows, "stopped at write {$stopAt}");
        }
    }

    public function test_the_second_call_is_told_what_the_first_wrote_and_can_write_it_again_on_purpose(): void
    {
        $say = fn (array $more = []): TestResponse => $this->ask('post-talk-message', ['group_id' => $this->group->getKey(), 'body' => 'yes', ...$more]);
        $first = $say()->json('result.structuredContent.message.id');
        $this->travel(40)->seconds();

        $told = $say()->assertJsonPath('result.isError', true)->json('result.content.0.text');
        $this->assertStringContainsString("40 seconds ago: it made group message {$first}.", $told);

        $second = $say(['repeat_of' => $first])->assertJsonPath('result.isError', false)->json('result.structuredContent.message.id');
        $this->assertNotSame($first, $second);
        // Its answer lost as well: the same id does not stand for a third.
        $this->assertStringContainsString("it made group message {$second}.", $say(['repeat_of' => $first])->json('result.content.0.text'));
        $this->assertSame(2, GroupMessage::query()->count());

        $this->travel(WrittenOnce::MINUTES)->minutes();
        $say()->assertJsonPath('result.isError', false);
        $this->assertSame(3, GroupMessage::query()->count());
    }

    public function test_only_the_same_call_of_the_same_member_counts(): void
    {
        $body = ['group_id' => $this->group->getKey(), 'body' => 'yes'];
        $this->ask('post-talk-message', $body)->assertJsonPath('result.isError', false);
        $this->ask('post-talk-message', ['body' => 'yes', 'group_id' => $this->group->getKey()])->assertJsonPath('result.isError', true);
        $this->ask('post-talk-message', [...$body, 'body' => 'yes!'])->assertJsonPath('result.isError', false);

        $this->me = $this->other;
        $this->ask('post-talk-message', $body)->assertJsonPath('result.isError', false);
        $this->assertSame(3, GroupMessage::query()->count());
    }

    public function test_a_call_that_was_refused_may_be_made_again(): void
    {
        $body = ['group_id' => $this->group->getKey(), 'body' => 'yes'];
        GroupMember::query()->where('member_id', $this->me->getKey())->delete();
        $this->ask('post-talk-message', $body)->assertJsonPath('result.isError', true);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->me->getKey()]);

        $this->ask('post-talk-message', $body)->assertJsonPath('result.isError', false);
    }

    public function test_what_was_deleted_since_may_be_written_again(): void
    {
        $entry = ['group_id' => $this->group->getKey(), 'title' => 'Camp', 'date' => '2027-01-05'];
        $id = $this->ask('add-calendar-entry', $entry)->json('result.structuredContent.entry.entryId');
        $this->ask('delete-calendar-entry', ['entry_id' => $id])->assertJsonPath('result.isError', false);

        $this->ask('add-calendar-entry', $entry)->assertJsonPath('result.isError', false);
        $this->ask('add-calendar-entry', $entry)->assertJsonPath('result.isError', true);
        $this->assertSame(1, GroupCalendarEntry::query()->count());
    }

    public function test_the_line_on_the_timeline_that_tells_of_a_post_is_made_as_well(): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryAutoTimelinePost, true);
        $this->setSnsSetting(SnsSettingKey::GroupAutoTimelinePost, true);

        foreach (['post-diary', 'post-topic', 'post-event'] as $n => $tool) {
            $arguments = $this->arguments($tool);
            $this->ask($tool, $arguments)->assertJsonPath('result.isError', false);
            $this->assertSame($n + 1, TimelinePost::query()->count(), $tool);
            $this->ask($tool, $arguments)->assertJsonPath('result.isError', true);
            $this->assertSame($n + 1, TimelinePost::query()->count(), $tool);
        }
    }

    public function test_arguments_that_are_none_are_refused_in_words(): void
    {
        $token = ['Authorization' => 'Bearer '.$this->token($this->me)];
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'post-talk-message', 'arguments' => 'abc']], $token)
            ->assertJsonPath('error.code', -32602);
        $this->call('POST', '/mcp', [], [], [], $this->transformHeadersToServerVars([...$token, 'Content-Type' => 'application/json', 'Accept' => 'application/json']),
            '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"post-talk-message","arguments":{"group_id":1e999,"body":"x"}}}')
            ->assertOk()->assertJsonPath('result.isError', true);
    }

    public function test_the_record_does_not_hold_the_words_and_does_not_stay(): void
    {
        $this->ask('send-direct-message', ['member_id' => $this->other->getKey(), 'body' => 'secret'])->assertJsonPath('result.isError', false);
        $this->assertStringNotContainsString('secret', (string) json_encode(McpWrite::all()));
        $this->assertNotContains(hash('sha256', 'secret'), McpWrite::pluck('call_hash'));

        $this->travel(SentOnce::MINUTES + 1)->minutes();
        $this->artisan('model:prune', ['--model' => [McpWrite::class]]);
        $this->assertSame(0, McpWrite::query()->count());
    }

    private static function tool(string $case): string
    {
        return explode(':', $case)[0];
    }

    /** @param  array<string, mixed>  $arguments */
    private function ask(string $tool, array $arguments): TestResponse
    {
        $token = $this->token($this->me);
        $this->freshRequestState();

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], ['Authorization' => 'Bearer '.$token]);
    }

    /** Whether $call got as far as its write number $at, and was stopped there. */
    private function stoppedAt(int $at, Closure $call): bool
    {
        $n = 0;
        $down = false;
        $on = true;
        $stop = function () use (&$n, &$down, &$on, $at): void {
            // Nothing after the stop is written either, whatever catches it.
            if ($on && ($down || $n++ === $at)) {
                $down = true;
                throw new RuntimeException('Stopped.');
            }
        };
        DB::connection()->beforeExecuting(function (string $sql) use ($stop): void {
            if (preg_match('/^\s*(insert|update|delete)/i', $sql) === 1 && ! preg_match('/["`](cache|cache_locks|sessions|personal_access_tokens)["`]/', $sql)) {
                $stop();
            }
        });
        Event::listen(TransactionCommitted::class, $stop);

        try {
            $call();
        } catch (RuntimeException) {
        } finally {
            $on = false;
        }

        return $down;
    }

    /** @return array<string, int|list<string>> what there is, without the ids and times a second try makes other */
    private function rows(): array
    {
        $rows = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            if (in_array($table, ['cache', 'cache_locks', 'sessions', 'personal_access_tokens', 'migrations', 'sqlite_sequence'], true)) {
                continue;
            }
            $rows[$table] = DB::table($table)->get()->map(function (object $row): string {
                $kept = array_filter((array) $row, static fn (string $column): bool => $column !== 'id' && ! str_ends_with($column, '_at') && ! str_ends_with($column, '_id') && $column !== 'data', ARRAY_FILTER_USE_KEY);

                return (string) json_encode($kept);
            })->sort()->values()->all();
        }

        return array_filter($rows);
    }
}
