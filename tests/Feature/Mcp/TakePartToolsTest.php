<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\EditEventTool;
use App\Mcp\Tools\ListEventsTool;
use App\Mcp\Tools\PostDiaryTool;
use App\Mcp\Tools\PostEventTool;
use App\Mcp\Tools\PostTimelinePostTool;
use App\Mcp\Tools\PostTopicTool;
use App\Mcp\Tools\ReadEventTool;
use App\Mcp\Tools\SetEventNonMemberTool;
use App\Mcp\Tools\SetEventParticipationTool;
use App\Mcp\Tools\VoteInPollTool;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventSlot;
use App\Models\GroupEventWait;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Poll;
use App\Models\TimelinePost;
use App\Support\BodyFormat;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** Starting a post of one's own, and saying that one comes or what one wants. */
class TakePartToolsTest extends McpTestCase
{
    private const NO_EVENT = 'No such group or event — or it is not yours to read.';

    private Group $group;

    private Member $me;

    private Member $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::GroupEvent, Feature::Timeline, Feature::Polls, Feature::Friend] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, true);
        $this->travelTo('2026-06-10 12:00:00');
        $this->group = $this->group();
        $this->me = $this->memberOf($this->group);
        $this->other = $this->memberOf($this->group);
        Sanctum::actingAs($this->me, McpAbilities::granted(readOnly: false));
    }

    public function test_a_timeline_post_goes_to_all_members_unless_another_audience_is_named(): void
    {
        OpenPneServer::tool(PostTimelinePostTool::class, ['body' => " Hello\r\n#walk "])->assertOk();
        OpenPneServer::tool(PostTimelinePostTool::class, ['body' => 'For me', 'visibility' => 'private'])->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('post.visibility', 'private')->etc());

        [$first, $second] = TimelinePost::query()->orderBy('id')->get()->all();
        $this->assertSame(["Hello\n#walk", Visibility::Members, Visibility::Private], [$first->body, $first->visibility, $second->visibility]);
        $this->assertSame(1, $first->tags()->count());
        $this->assertSame(1, $this->other->notifications()->count());
    }

    public function test_a_timeline_post_cannot_be_opened_to_the_web_from_here(): void
    {
        $this->assertSame(['members', 'friends', 'private'], $this->audiences());
        OpenPneServer::tool(PostTimelinePostTool::class, ['body' => 'x', 'visibility' => 'open'])->assertHasErrors();
        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $this->assertSame(['members', 'private'], $this->audiences());
        OpenPneServer::tool(PostTimelinePostTool::class, ['body' => 'x', 'visibility' => 'friends'])->assertHasErrors();
        OpenPneServer::tool(PostTimelinePostTool::class, ['body' => str_repeat('x', 141)])->assertHasErrors();
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, false);
        OpenPneServer::tool(PostTimelinePostTool::class, ['body' => 'x'])->assertHasErrors(['This site takes no new posts on the timeline.']);

        $this->assertDatabaseCount('timeline_posts', 0);
    }

    /** @return list<string> */
    private function audiences(): array
    {
        return app(PostTimelinePostTool::class)->toArray()['inputSchema']['properties']['visibility']['enum'];
    }

    public function test_a_topic_is_started_and_the_group_is_told(): void
    {
        OpenPneServer::tool(PostTopicTool::class, ['group_id' => $this->group->getKey(), 'title' => 'Walk', 'body' => '**Where?**', 'format' => 'markdown'])->assertOk();

        $topic = GroupTopic::query()->sole();
        $this->assertSame(['Walk', '**Where?**', BodyFormat::Markdown, $this->me->getKey()], [$topic->name, $topic->body, $topic->format, $topic->member_id]);
        $this->assertSame(1, $this->other->notifications()->count());
    }

    /**
     * An AI may send "" for what it does not use.
     *
     * @param  class-string<PostTopicTool|PostEventTool>  $tool
     */
    #[TestWith([PostTopicTool::class, GroupTopic::class])]
    #[TestWith([PostEventTool::class, GroupEvent::class])]
    public function test_a_blank_format_is_one_left_out(string $tool, string $model): void
    {
        OpenPneServer::tool($tool, $this->event(['format' => '']))->assertOk();

        $this->assertSame(BodyFormat::Plain, $model::query()->sole()->format);
    }

    public function test_blank_slots_are_none_sent(): void
    {
        OpenPneServer::tool(PostEventTool::class, $this->event(['slots' => '']))->assertOk();
        $event = GroupEvent::query()->sole();
        $this->assertSame(0, $event->slots()->count());

        $this->change($event, ['slots' => [['name' => 'Cook']]])->assertOk();
        $this->change($event, ['slots' => ' ', 'place' => 'Lake'])->assertOk();
        $this->assertSame([1, 'Lake'], [$event->slots()->count(), $event->fresh()->area]);
    }

    public function test_new_posts_share_one_budget_of_the_member(): void
    {
        config(['openpne.throttle.posting' => 2]);

        OpenPneServer::tool(PostTimelinePostTool::class, ['body' => 'x'])->assertOk();
        OpenPneServer::tool(PostTopicTool::class, ['group_id' => $this->group->getKey(), 'title' => 'x', 'body' => 'x'])->assertOk();
        OpenPneServer::tool(PostEventTool::class, $this->event())->assertHasErrors(['Too many posts and changes.']);
        $this->assertDatabaseCount('group_events', 0);

        $this->travel(61)->seconds();
        OpenPneServer::tool(PostEventTool::class, $this->event())->assertOk();
    }

    /** @return array<string, mixed> */
    private function event(array $changes = []): array
    {
        return [...['group_id' => $this->group->getKey(), 'title' => 'Picnic', 'body' => 'Bring food', 'date' => '2026-06-20', 'place' => 'Park'], ...$changes];
    }

    public function test_an_event_is_announced_with_its_arrangements_and_without_joining_it(): void
    {
        OpenPneServer::tool(PostEventTool::class, $this->event(['start_time' => '10:30', 'date_note' => 'to noon', 'application_deadline' => '2026-06-18', 'capacity' => 5]))
            ->assertOk()
            ->assertStructuredContent(['event' => [
                'eventId' => GroupEvent::query()->sole()->getKey(), 'groupId' => $this->group->getKey(), 'title' => 'Picnic',
                'date' => '2026-06-20', 'startTime' => '10:30', 'timezone' => config('app.timezone'), 'dateNote' => 'to noon', 'place' => 'Park',
                'applicationDeadline' => '2026-06-18', 'deadlinePassed' => false, 'capacity' => 5, 'waitingList' => true, 'ended' => false, 'slots' => [],
            ]]);

        $this->assertSame(0, GroupEvent::query()->sole()->participants()->count());
        $this->assertSame(1, $this->other->notifications()->count());
        OpenPneServer::tool(PostEventTool::class, $this->event())->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('event.startTime', null)->where('event.capacity', null)->where('event.dateNote', null)->etc());
    }

    public function test_an_event_may_be_announced_before_its_place_is_known(): void
    {
        foreach ([['place' => ' '], ['place' => null], []] as $place) {
            OpenPneServer::tool(PostEventTool::class, [...array_diff_key($this->event(), ['place' => 0]), ...$place])->assertOk()
                ->assertStructuredContent(fn ($json) => $json->where('event.place', null)->etc());
        }
        $this->assertSame(['', '', ''], GroupEvent::query()->pluck('area')->all());
    }

    /** @param  array<string, mixed>  $changes */
    #[DataProvider('impossible')]
    public function test_an_event_the_form_would_refuse_is_refused(array $changes): void
    {
        OpenPneServer::tool(PostEventTool::class, $this->event($changes))->assertHasErrors();
        $this->assertDatabaseCount('group_events', 0);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function impossible(): array
    {
        return [
            'a day that has passed' => [['date' => '2026-06-09']],
            'no such day' => [['date' => '2026-02-30']],
            'another way to write a day' => [['date' => '20 June']],
            'no day' => [['date' => null]],
            'no title' => [['title' => '']],
            'no such time' => [['start_time' => '25:00']],
            'a deadline after the day' => [['application_deadline' => '2026-06-21']],
            'a deadline that has passed' => [['application_deadline' => '2026-06-09']],
            'a capacity below none' => [['capacity' => -1]],
            'a capacity no column holds' => [['capacity' => 3000000000]],
            'a list for a note' => [['date_note' => ['x']]],
            'pictures' => [['images' => ['x']]],
        ];
    }

    public function test_a_blank_argument_is_one_left_empty(): void
    {
        $blank = ['start_time' => '', 'application_deadline' => '', 'capacity' => '', 'date_note' => ''];
        OpenPneServer::tool(PostEventTool::class, $this->event($blank))->assertOk();
        $event = GroupEvent::query()->sole();
        $this->assertSame([null, null, null, ''], [$event->open_time, $event->application_deadline, $event->capacity, $event->open_date_comment]);

        $event = $this->announced();
        $this->change($event, $blank)->assertOk();
        $event->refresh();
        $this->assertSame([null, null, null, ''], [$event->open_time, $event->application_deadline, $event->capacity, $event->open_date_comment]);

        foreach ([PostTimelinePostTool::class, PostDiaryTool::class] as $tool) {
            OpenPneServer::tool($tool, ['body' => 'x', 'title' => 'x', 'visibility' => ''])->assertHasErrors();
        }
    }

    public function test_changing_an_event_and_joining_spend_the_same_budget(): void
    {
        config(['openpne.throttle.posting' => 2]);
        $event = $this->announced();

        $this->change($event, ['place' => 'One'])->assertOk();
        OpenPneServer::tool(SetEventParticipationTool::class, ['event_id' => $event->getKey(), 'participating' => true])->assertOk();
        $this->change($event, ['place' => 'Two'])->assertHasErrors(['Too many posts and changes.']);
        OpenPneServer::tool(SetEventParticipationTool::class, ['event_id' => $event->getKey(), 'participating' => false])->assertHasErrors(['Too many posts and changes.']);
        $this->assertSame('One', $event->fresh()->area);
    }

    public function test_a_deadline_is_measured_against_the_day_another_change_has_just_set(): void
    {
        $event = $this->announced(['application_deadline' => null]);
        // Saved after the tool has read the event and before it takes the lock.
        $done = false;
        DB::listen(function (QueryExecuted $query) use ($event, &$done): void {
            if (! $done && str_contains($query->sql, 'group_members')) {
                $done = true;
                GroupEvent::whereKey($event->getKey())->update(['open_date' => '2026-06-12']);
            }
        });

        $this->change($event, ['application_deadline' => '2026-06-15'])->assertHasErrors([__('The application deadline must be on or before the open date.')]);
        $this->assertTrue($done);
        $this->assertNull($event->fresh()->application_deadline);
    }

    /** @param  class-string<PostTopicTool|PostEventTool>  $tool */
    #[TestWith([PostTopicTool::class, GroupTopic::class])]
    #[TestWith([PostEventTool::class, GroupEvent::class])]
    public function test_a_group_that_goes_meanwhile_is_one_that_is_not_there(string $tool, string $model): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'group_members')) {
                Group::query()->whereKey($this->group->getKey())->delete();
            }
        });

        OpenPneServer::tool($tool, $this->event())->assertHasErrors(['it is not yours to read.']);
        $this->assertSame(0, $model::query()->count());
    }

    public function test_a_board_that_takes_no_post_of_the_members_answers_as_one_that_is_not_there(): void
    {
        $foreign = $this->group();
        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);

        foreach ([$this->group->getKey(), $foreign->getKey(), 999999] as $id) {
            OpenPneServer::tool(PostTopicTool::class, ['group_id' => $id, 'title' => 'x', 'body' => 'x'])->assertHasErrors(['No such group or topic']);
            OpenPneServer::tool(PostEventTool::class, $this->event(['group_id' => $id]))->assertHasErrors([self::NO_EVENT]);
        }
        $this->assertDatabaseCount('group_topics', 0);
        $this->assertDatabaseCount('group_events', 0);
    }

    private function announced(array $attributes = []): GroupEvent
    {
        return GroupEvent::factory()->create([...[
            'group_id' => $this->group->getKey(), 'member_id' => $this->me->getKey(), 'open_date' => '2026-06-20', 'open_time' => '10:00',
            'open_date_comment' => 'to noon', 'area' => 'Park', 'application_deadline' => '2026-06-15', 'capacity' => 5, 'body' => 'Bring food',
        ], ...$attributes]);
    }

    private function change(GroupEvent $event, array $changes): TestResponse
    {
        return OpenPneServer::tool(EditEventTool::class, ['event_id' => $event->getKey(), ...$changes]);
    }

    public function test_only_what_is_sent_changes_and_those_taking_part_are_told(): void
    {
        $event = $this->announced();
        $event->participants()->attach($this->other);

        $this->change($event, ['place' => 'Hall'])->assertOk();
        $event->refresh();
        $this->assertSame(
            ['Hall', '2026-06-20', '10:00', 'to noon', '2026-06-15', 5, 'Bring food'],
            [$event->area, $event->open_date->format('Y-m-d'), $event->open_time, $event->open_date_comment, $event->application_deadline->format('Y-m-d'), $event->capacity, $event->body],
        );
        $this->assertSame(1, $this->other->notifications()->count());

        $this->change($event, ['start_time' => null, 'application_deadline' => null, 'capacity' => null, 'date_note' => null, 'place' => null])->assertOk();
        $event->refresh();
        $this->assertSame([null, null, null, '', ''], [$event->open_time, $event->application_deadline, $event->capacity, $event->open_date_comment, $event->area]);
    }

    public function test_a_deadline_that_has_passed_does_not_stop_another_change(): void
    {
        $event = $this->announced(['application_deadline' => '2026-06-01']);

        $this->change($event, ['place' => 'Hall'])->assertOk();
        $this->change($event, ['date' => '2026-05-31'])->assertHasErrors([__('The application deadline must be on or before the open date.')]);
        $this->change($event, ['date' => null])->assertHasErrors();
        $this->change($event, [])->assertHasErrors(['Nothing to change was sent.']);
        $this->assertSame('2026-06-20', $event->fresh()->open_date->format('Y-m-d'));
    }

    public function test_another_members_event_is_not_one_to_change(): void
    {
        $event = $this->announced(['member_id' => $this->other->getKey()]);
        GroupMember::query()->where('member_id', $this->me->getKey())->update(['role' => GroupRole::Admin]);

        $this->change($event, ['place' => 'Hall'])->assertHasErrors([self::NO_EVENT]);
        $this->change($event->replicate()->forceFill(['id' => 999999]), ['place' => 'Hall'])->assertHasErrors([self::NO_EVENT]);
        $this->assertSame('Park', $event->fresh()->area);
    }

    public function test_joining_and_cancelling_settle_where_they_point(): void
    {
        $event = $this->announced(['member_id' => $this->other->getKey()]);
        $say = fn (bool $participating): TestResponse => OpenPneServer::tool(SetEventParticipationTool::class, ['event_id' => $event->getKey(), 'participating' => $participating]);

        foreach ([[true, 1], [true, 1], [false, 0], [false, 0]] as [$participating, $count]) {
            $say($participating)->assertOk()->assertStructuredContent(['eventId' => $event->getKey(), 'participating' => $participating, 'slotId' => null, 'waitingPosition' => null, 'participantCount' => $count]);
        }
    }

    public function test_an_event_that_takes_nobody_says_why_and_a_foreign_one_nothing(): void
    {
        $join = fn (GroupEvent $event): TestResponse => OpenPneServer::tool(SetEventParticipationTool::class, ['event_id' => $event->getKey(), 'participating' => true]);
        $full = $this->announced(['capacity' => 1]);
        $full->participants()->attach($this->other);

        $join($full)->assertHasErrors([__('This event is full.').' wait_if_full puts you on its waiting list.']);
        $full->update(['accepts_waiting' => false]);
        $join($full)->assertHasErrors([__('This event is full.').' It has no waiting list.']);
        GroupEventWait::create(['group_event_id' => $full->getKey(), 'member_id' => $this->me->getKey()]);
        $join($full)->assertHasErrors([__('This event is full.').' You are on its waiting list and keep your turn.']);
        $join($this->announced(['application_deadline' => '2026-06-01']))->assertHasErrors([__('The application deadline has passed.')]);
        $join($this->announced(['open_date' => '2026-06-01', 'application_deadline' => null]))->assertHasErrors([__('This event has closed.')]);
        $join($this->announced(['group_id' => $this->group()->getKey()]))->assertHasErrors([self::NO_EVENT]);
        $this->assertDatabaseMissing('group_event_members', ['member_id' => $this->me->getKey()]);
    }

    public function test_a_full_event_takes_the_member_on_its_waiting_list_when_asked_to(): void
    {
        $event = $this->announced(['capacity' => 1]);
        $event->participants()->attach($this->other);
        $say = fn (array $arguments): TestResponse => OpenPneServer::tool(SetEventParticipationTool::class, ['event_id' => $event->getKey(), ...$arguments])->assertOk();
        $read = fn (): TestResponse => OpenPneServer::tool(ReadEventTool::class, ['event_id' => $event->getKey()])->assertOk();
        $listed = fn (bool $waiting): TestResponse => OpenPneServer::tool(ListEventsTool::class, [])->assertStructuredContent(fn ($json) => $json->where('events.0.waiting', $waiting)->etc());

        $say(['participating' => true, 'wait_if_full' => true])->assertStructuredContent(['eventId' => $event->getKey(), 'participating' => false, 'slotId' => null, 'waitingPosition' => 1, 'participantCount' => 1]);
        $read()->assertStructuredContent(fn ($json) => $json->where('event.waitingPosition', 1)->where('event.waitingCount', 1)->has('event.waitingMembers', 1)->etc());
        $listed(true);

        $say(['participating' => false])->assertStructuredContent(fn ($json) => $json->where('waitingPosition', null)->etc());
        $read()->assertStructuredContent(fn ($json) => $json->where('event.waitingCount', 0)->etc());
        $listed(false);

        $event->update(['capacity' => 2]);
        $say(['participating' => true, 'wait_if_full' => true])->assertStructuredContent(['eventId' => $event->getKey(), 'participating' => true, 'slotId' => null, 'waitingPosition' => null, 'participantCount' => 2]);
    }

    private function poll(?GroupTopic $topic = null, bool $multiple = false): Poll
    {
        CreatePoll::in($topic ?? GroupTopic::factory()->create(['group_id' => $this->group->getKey()]), new PollDraft('Which day?', ['Sat', 'Sun'], multiple: $multiple));

        return Poll::query()->latest('id')->firstOrFail();
    }

    private function vote(Poll $poll, int $option, array $more = []): TestResponse
    {
        return OpenPneServer::tool(VoteInPollTool::class, ['poll_id' => $poll->getKey(), 'option_id' => $option, ...$more]);
    }

    public function test_a_vote_moves_and_can_be_taken_back(): void
    {
        $poll = $this->poll();
        [$saturday, $sunday] = $poll->options->modelKeys();
        $mine = fn (TestResponse $answer, array $expected) => $answer->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('poll.options.0.mine', $expected[0])->where('poll.options.1.mine', $expected[1])->etc());

        $mine($this->vote($poll, $saturday), [true, false]);
        $mine($this->vote($poll, $sunday), [false, true]);
        $mine($this->vote($poll, $sunday, ['chosen' => false]), [false, false]);
    }

    public function test_a_vote_is_refused_where_the_member_has_none(): void
    {
        $poll = $this->poll();
        $option = $poll->options->first()->getKey();
        $foreign = $this->poll(GroupTopic::factory()->create(['group_id' => $this->group()->getKey()]));

        $this->vote($poll, $foreign->options->first()->getKey())->assertHasErrors(['No such poll']);
        // Readable by everyone, and only its members vote.
        $this->vote($foreign, $foreign->options->first()->getKey())->assertHasErrors(['No such poll']);
        $poll->update(['closed_at' => now()]);
        $this->vote($poll, $option)->assertHasErrors([__('This poll has ended.')]);
        $this->assertDatabaseCount('poll_votes', 0);
    }

    public function test_an_event_with_slots_is_joined_in_one_of_them(): void
    {
        $event = $this->announced();
        [$desk, $kitchen] = array_map(fn (string $name, int $position): int => GroupEventSlot::query()->create(['group_event_id' => $event->getKey(), 'name' => $name, 'capacity' => 1, 'position' => $position])->getKey(), ['Desk', 'Kitchen'], [0, 1]);
        $say = fn (array $with): TestResponse => OpenPneServer::tool(SetEventParticipationTool::class, ['event_id' => $event->getKey(), 'participating' => true, ...$with]);

        $say([])->assertHasErrors([__('Choose a slot of this event.').' read-event lists them in slots; name one with slot_id.']);
        $say(['slot_id' => $desk])->assertStructuredContent(fn ($json) => $json->where('slotId', $desk)->etc());
        $say(['slot_id' => $kitchen])->assertStructuredContent(fn ($json) => $json->where('slotId', $kitchen)->where('participantCount', 1)->etc());
        $say(['slot_id' => $desk, 'wait_if_full' => true])->assertStructuredContent(fn ($json) => $json->where('slotId', $desk)->etc());
        $event->participants()->attach($this->other, ['group_event_slot_id' => $kitchen]);
        $say(['slot_id' => $kitchen, 'wait_if_full' => true])->assertHasErrors([__('This slot is full.').' You keep the slot you are in.']);
        $event->participants()->detach($this->other);
        $say(['slot_id' => $kitchen])->assertOk();
        OpenPneServer::tool(ReadEventTool::class, ['event_id' => $event->getKey()])->assertStructuredContent(fn ($json) => $json->where('event.slots.1', ['slotId' => $kitchen, 'name' => 'Kitchen', 'capacity' => 1, 'participantCount' => 1, 'waitingCount' => 0])->where('event.slotId', $kitchen)->where('event.participants.0.slotId', $kitchen)->etc());
    }

    public function test_slots_are_announced_and_edited_as_a_whole_list(): void
    {
        OpenPneServer::tool(PostEventTool::class, $this->event(['slots' => [['name' => 'Desk', 'capacity' => 1], ['name' => 'Kitchen']]]))->assertOk();
        $event = GroupEvent::query()->latest('id')->firstOrFail();
        $edit = fn (array $with): TestResponse => OpenPneServer::tool(EditEventTool::class, ['event_id' => $event->getKey(), ...$with]);
        $desk = $event->slots->first()->getKey();

        $edit(['capacity' => 5])->assertHasErrors([__('This event has slots, each with a capacity of its own.')]);
        $edit(['place' => 'Park', 'slots' => null])->assertOk();
        $edit(['slots' => [['slot_id' => $desk, 'name' => 'Desk'], ['name' => 'Desk ']]])->assertHasErrors();
        $this->assertCount(2, $event->fresh()->slots);
        $edit(['slots' => [['slot_id' => $desk, 'name' => 'Front desk', 'capacity' => 2]]])->assertOk();
        $this->assertSame([[$desk, 'Front desk', 2]], $event->fresh()->slots->map(fn (GroupEventSlot $slot): array => [$slot->getKey(), $slot->name, $slot->capacity])->all());
        $edit(['slots' => []])->assertOk();
        $this->assertCount(0, $event->fresh()->slots);
    }

    public function test_an_event_with_a_capacity_is_split_by_its_slots_alone(): void
    {
        $event = $this->announced(['member_id' => $this->me->getKey(), 'capacity' => 5]);

        OpenPneServer::tool(EditEventTool::class, ['event_id' => $event->getKey(), 'slots' => [['name' => 'Desk', 'capacity' => '']]])->assertOk()
            ->assertStructuredContent(fn ($json) => $json->where('event.capacity', null)->where('event.slots.0.name', 'Desk')->where('event.slots.0.capacity', null)->etc());
    }

    public function test_an_organizer_signs_up_somebody_without_an_account(): void
    {
        $mine = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->me->getKey(), 'open_date' => today()->addWeek(), 'application_deadline' => null, 'capacity' => 1]);
        $set = fn (GroupEvent $event, string $name, bool $in = true): TestResponse => OpenPneServer::tool(SetEventNonMemberTool::class, ['event_id' => $event->getKey(), 'name' => $name, 'participating' => $in]);

        $set($mine, " Toshi\u{3000}")->assertOk()->assertStructuredContent(fn ($json) => $json->where('name', 'Toshi')->where('changed', true)->where('participantCount', 1)->etc());
        $set($mine, 'Toshi')->assertOk()->assertStructuredContent(fn ($json) => $json->where('changed', false)->where('participantCount', 1)->etc());
        $set($mine, 'Ume')->assertHasErrors([__('This event is full.')]);
        OpenPneServer::tool(ReadEventTool::class, ['event_id' => $mine->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('event.participantCount', 1)->where('event.nonMemberCount', 1)->where('event.nonMembers', [['name' => 'Toshi', 'slotId' => null]])->etc());

        Sanctum::actingAs($this->other, McpAbilities::granted(readOnly: false));
        $set($mine, 'Ume')->assertHasErrors(['Only who announced this event and the administrators of its group add people to it.']);
        $set(GroupEvent::factory()->create(['group_id' => $this->group(TopicReadAccess::MembersOnly)->getKey()]), 'Ume')->assertHasErrors([self::NO_EVENT]);
        OpenPneServer::tool(ReadEventTool::class, ['event_id' => $mine->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('event.nonMemberCount', 1)->where('event.nonMembers', null)->etc())->assertDontSee('Toshi');

        Sanctum::actingAs($this->me, McpAbilities::granted(readOnly: false));
        $mine->update(['capacity' => null]);
        OpenPneServer::tool(SetEventParticipationTool::class, ['event_id' => $mine->getKey(), 'participating' => true])->assertStructuredContent(fn ($json) => $json->where('participantCount', 2)->etc());
        $set($mine, 'Toshi', false)->assertOk()->assertStructuredContent(fn ($json) => $json->where('changed', true)->where('participantCount', 1)->etc());
    }
}
