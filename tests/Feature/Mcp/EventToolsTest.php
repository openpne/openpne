<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\GroupEvent\Queries\UpcomingGroupEvents;
use App\Features\GroupEvent\Serializers\McpGroupEventSerializer;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListEventsTool;
use App\Mcp\Tools\ReadEventTool;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Testing\TestResponse;

class EventToolsTest extends TalkToolsTestCase
{
    private Group $group;

    private Member $reader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(Feature::GroupEvent->settingKey(), true);
        $this->setSnsSetting(Feature::Polls->settingKey(), true);
        $this->group = $this->group(TopicReadAccess::MembersOnly);
        $this->reader = $this->memberOf($this->group);
    }

    private function event(array $attributes = [], ?Group $group = null): GroupEvent
    {
        return GroupEvent::factory()->create(['group_id' => ($group ?? $this->group)->getKey(), ...$attributes]);
    }

    /** @param  array<string, mixed>  $arguments */
    private function read(string $tool, array $arguments = [], ?Member $as = null): TestResponse
    {
        $this->acting($as ?? $this->reader);

        return OpenPneServer::tool($tool, $arguments);
    }

    /** @return list<string> */
    private function titles(TestResponse $answer): array
    {
        $titles = [];
        $answer->assertStructuredContent(function ($json) use (&$titles): void {
            $titles = array_column($json->toArray()['events'], 'title');
            $json->etc();
        });

        return $titles;
    }

    public function test_it_lists_what_is_ahead_the_soonest_first(): void
    {
        $day = today()->addDays(3);
        $this->event(['name' => 'later', 'open_date' => today()->addMonth()]);
        $this->event(['name' => 'over', 'open_date' => today()->subDay()]);
        $this->event(['name' => 'evening', 'open_date' => $day, 'open_time' => '19:00']);
        $this->event(['name' => 'morning', 'open_date' => $day, 'open_time' => '09:30']);
        $this->event(['name' => 'today', 'open_date' => today()]);
        $this->event(['name' => 'elsewhere'], $this->group());

        $this->travelTo(today()->setTime(23, 0));
        $this->assertSame(['today', 'morning', 'evening', 'later'], $this->titles($this->read(ListEventsTool::class)));
        $this->assertSame(['today', 'morning', 'evening', 'later'], $this->titles($this->read(ListEventsTool::class, ['group_id' => $this->group->getKey()])));
    }

    public function test_by_activity_it_lists_past_ones_too(): void
    {
        $this->event(['name' => 'over', 'open_date' => today()->subYear(), 'bumped_at' => now()]);
        $ahead = $this->event(['name' => 'ahead', 'bumped_at' => now()->subHour()]);
        $ahead->participants()->attach($this->reader);

        foreach ([[], ['group_id' => $this->group->getKey()]] as $where) {
            $answer = $this->read(ListEventsTool::class, ['sort' => 'active', ...$where]);
            $this->assertSame(['over', 'ahead'], $this->titles($answer));
            $answer->assertStructuredContent(fn ($json) => $json->where('events.0.ended', true)->where('events.1.participantCount', 1)->etc());
        }
    }

    public function test_the_list_pages(): void
    {
        foreach (range(0, UpcomingGroupEvents::PER_PAGE) as $i) {
            $this->event(['name' => "event {$i}", 'open_date' => today()->addDays($i)]);
        }

        $this->read(ListEventsTool::class)->assertStructuredContent(fn ($json) => $json->where('hasMore', true)->count('events', UpcomingGroupEvents::PER_PAGE)->etc());
        $this->assertSame(['event '.UpcomingGroupEvents::PER_PAGE], $this->titles($this->read(ListEventsTool::class, ['page' => 2])));
    }

    public function test_an_event_reads_whole(): void
    {
        $event = $this->event([
            'name' => 'Picnic', 'body' => 'Bring a hat.', 'open_date' => '2027-04-03', 'open_time' => '10:00', 'open_date_comment' => 'rain or shine',
            'area' => 'The park', 'application_deadline' => '2027-04-01', 'capacity' => 10,
        ]);
        $ai = Member::factory()->aiAccount($this->reader)->create();
        $event->participants()->attach($this->reader);
        $event->participants()->attach($ai);
        CreatePoll::in($event, new PollDraft('Which way?', ['Bus', 'Train']));
        $comment = GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'body' => 'See you there']);
        $this->travelTo('2027-04-02 12:00');

        $this->read(ReadEventTool::class, ['event_id' => $event->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('event.title', 'Picnic')
            ->where('event.body', 'Bring a hat.')
            ->where('event.groupId', $this->group->getKey())
            ->where('event.date', '2027-04-03')
            ->where('event.startTime', '10:00')
            ->where('event.dateNote', 'rain or shine')
            ->where('event.place', 'The park')
            ->where('event.applicationDeadline', '2027-04-01')
            ->where('event.deadlinePassed', true)
            ->where('event.ended', false)
            ->where('event.capacity', 10)
            ->where('event.participantCount', 2)
            ->where('event.participating', true)
            ->where('event.participants', [
                ['memberId' => $this->reader->getKey(), 'name' => $this->reader->name, 'isAi' => false, 'slotId' => null],
                ['memberId' => $ai->getKey(), 'name' => $ai->name, 'isAi' => true, 'slotId' => null],
            ])
            ->where('event.poll.question', 'Which way?')
            ->where('event.comments.0.body', 'See you there')
            ->where('event.hasMoreComments', false)
            ->where('event.lastEventCommentId', $comment->getKey())
            ->etc());
    }

    public function test_what_was_not_filled_in_is_null(): void
    {
        $event = $this->event(['open_date_comment' => '', 'area' => '']);

        $this->read(ReadEventTool::class, ['event_id' => $event->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('event.startTime', null)->where('event.dateNote', null)->where('event.place', null)
            ->where('event.applicationDeadline', null)->where('event.capacity', null)->where('event.participating', false)->etc());
    }

    public function test_a_list_shortens_a_long_place_and_note(): void
    {
        $long = str_repeat('far ', 5000);
        $event = $this->event(['area' => $long, 'open_date_comment' => $long]);

        $answer = $this->read(ListEventsTool::class);
        $answer->assertStructuredContent(function ($json): void {
            $row = $json->toArray()['events'][0];
            $this->assertLessThan(300, mb_strlen($row['place'].$row['dateNote']));
            $this->assertStringStartsWith('far far', $row['place']);
            $json->etc();
        });
        $this->read(ReadEventTool::class, ['event_id' => $event->getKey()])->assertStructuredContent(fn ($json) => $json->where('event.place', $long)->etc());
    }

    public function test_a_long_thread_is_read_on_after_a_comment_id(): void
    {
        $event = $this->event();
        $ids = GroupEventComment::factory()->count(GroupEventCommentThread::SIZE + 1)->create(['group_event_id' => $event->getKey()])->modelKeys();

        $last = $ids[GroupEventCommentThread::SIZE - 1];
        $this->read(ReadEventTool::class, ['event_id' => $event->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('event.hasMoreComments', true)->where('event.lastEventCommentId', $last)->etc());
        $this->read(ReadEventTool::class, ['event_id' => $event->getKey(), 'after_event_comment_id' => $last])
            ->assertStructuredContent(fn ($json) => $json->count('event.comments', 1)->where('event.hasMoreComments', false)->etc());
    }

    public function test_the_names_stop_at_their_limit_and_the_count_does_not(): void
    {
        $event = $this->event();
        $event->participants()->attach(Member::factory()->count(McpGroupEventSerializer::MAX_PARTICIPANTS + 1)->create());

        $this->read(ReadEventTool::class, ['event_id' => $event->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('event.participantCount', McpGroupEventSerializer::MAX_PARTICIPANTS + 1)
            ->count('event.participants', McpGroupEventSerializer::MAX_PARTICIPANTS)->etc());
    }

    public function test_the_events_follow_the_read_access_of_the_screens(): void
    {
        $hidden = $this->event(['name' => 'members only']);
        $open = $this->event(['name' => 'for all'], $this->group());
        $outsider = Member::factory()->create();

        foreach ([[ListEventsTool::class, ['group_id' => $this->group->getKey()]], [ReadEventTool::class, ['event_id' => $hidden->getKey()]], [ReadEventTool::class, ['event_id' => 99999]]] as [$tool, $arguments]) {
            $this->read($tool, $arguments, $outsider)->assertHasErrors(['No such group or event'])->assertDontSee('members only');
        }
        $this->assertSame(['for all'], $this->titles($this->read(ListEventsTool::class, ['group_id' => $open->group_id], $outsider)));
        $this->read(ReadEventTool::class, ['event_id' => $open->getKey()], $outsider)->assertHasNoErrors();
        $this->assertSame([], $this->titles($this->read(ListEventsTool::class, [], $outsider)));
    }

    public function test_a_list_costs_the_same_however_long_it_is(): void
    {
        $cost = function (string $sort): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->read(ListEventsTool::class, ['sort' => $sort])->assertOk();

            return count(DB::getQueryLog());
        };
        $add = fn () => $this->event()->participants()->attach(Member::factory()->create());

        $add();
        $cost('upcoming');
        $few = array_map($cost, ['upcoming', 'active']);
        foreach (range(1, 5) as $ignored) {
            $add();
        }

        $this->assertSame($few, array_map($cost, ['upcoming', 'active']));
    }
}
