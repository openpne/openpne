<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupCalendar\Actions\DeleteCalendarEntry;
use App\Features\GroupCalendar\Actions\UpdateCalendarEntry;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\AddCalendarEntryTool;
use App\Mcp\Tools\DeleteCalendarEntryTool;
use App\Mcp\Tools\EditCalendarEntryTool;
use App\Mcp\Tools\ListCalendarEntriesTool;
use App\Mcp\Tools\ReadCalendarEntryTool;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Mcp\Tools\SkipCalendarDayTool;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Feature;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

class CalendarToolsTest extends McpTestCase
{
    private const REFUSED = 'No such group, message or entry';

    private Group $group;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(Feature::GroupEvent->settingKey(), true);
        $this->setSnsSetting(Feature::GroupCalendar->settingKey(), true);
        $this->travelTo('2026-12-26 10:00:00'); // a Saturday
        $this->group = $this->group(TopicReadAccess::MembersOnly);
        $this->member = $this->memberOf($this->group);
    }

    /** @param  array<string, mixed>  $attributes */
    private function entry(array $attributes = [], ?Group $group = null): GroupCalendarEntry
    {
        return GroupCalendarEntry::factory()->create(['group_id' => ($group ?? $this->group)->getKey(), 'start_date' => '2027-01-05', ...$attributes]);
    }

    /** @param  array<string, mixed>  $arguments */
    private function calling(string $tool, array $arguments = [], ?Member $as = null): TestResponse
    {
        Sanctum::actingAs($as ?? $this->member, McpAbilities::granted(readOnly: false));

        return OpenPneServer::tool($tool, $arguments);
    }

    /** @return array<string, mixed> */
    private function answer(TestResponse $answer): array
    {
        $got = [];
        $answer->assertHasNoErrors()->assertStructuredContent(function ($json) use (&$got): void {
            $got = $json->toArray();
            $json->etc();
        });

        return $got;
    }

    public function test_it_lists_the_days_of_every_joined_group_with_their_events(): void
    {
        $other = $this->group();
        GroupMember::factory()->create(['group_id' => $other->getKey(), 'member_id' => $this->member->getKey()]);
        $empty = $this->group();
        GroupMember::factory()->create(['group_id' => $empty->getKey(), 'member_id' => $this->member->getKey()]);
        $empty->forceFill(['topic_post_authority' => TopicPostAuthority::AdminsOnly])->save();
        $this->entry(['title' => 'elsewhere'], $this->group());

        $this->entry(['title' => 'practice', 'start_date' => '2026-12-01', 'repeats' => 'week', 'skipped_days' => ['2027-01-05'], 'note' => str_repeat('long ', 200)]);
        $this->entry(['title' => 'trip', 'start_date' => '2026-12-24', 'end_date' => '2026-12-27'], $other);
        $this->entry(['title' => 'over', 'start_date' => '2026-12-25']);
        $this->entry(['title' => 'far', 'start_date' => '2027-01-30']);
        $event = GroupEvent::factory()->create(['group_id' => $other->getKey(), 'open_date' => '2027-01-10']);
        $event->participants()->attach($this->member);

        $got = $this->answer($this->calling(ListCalendarEntriesTool::class));

        $this->assertSame(['2026-12-26', '2027-01-29', '2026-12-26'], [$got['from'], $got['to'], $got['today']]);
        $this->assertSame([['trip', ['2026-12-24']], ['practice', ['2026-12-29', '2027-01-12', '2027-01-19', '2027-01-26']]], array_map(fn (array $entry): array => [$entry['title'], $entry['days']], $got['entries']));
        $this->assertLessThan(400, mb_strlen($got['entries'][1]['note']));
        $this->assertSame([[$event->getKey(), true, false]], array_map(fn (array $one): array => [$one['eventId'], $one['participating'], $one['waiting']], $got['events']));
        $this->assertEqualsCanonicalizing(
            [[$this->group->getKey(), true], [$other->getKey(), true], [$empty->getKey(), false]],
            array_map(fn (array $group): array => [$group['groupId'], $group['canWrite']], $got['groups']),
        );
        $this->assertFalse($got['incomplete']);

        $one = $this->answer($this->calling(ListCalendarEntriesTool::class, ['group_id' => $this->group->getKey(), 'from' => '2027-01-30', 'to' => '2027-01-30']));
        $this->assertSame(['far'], array_column($one['entries'], 'title'));
    }

    public function test_the_days_asked_for_are_bounded(): void
    {
        $this->calling(ListCalendarEntriesTool::class, ['from' => '2027-01-02', 'to' => '2027-01-01'])->assertHasErrors(['no earlier than from']);
        $this->calling(ListCalendarEntriesTool::class, ['from' => '2027-01-01', 'to' => '2027-04-04'])->assertHasErrors(['at most 93 days']);
        $this->calling(ListCalendarEntriesTool::class, ['from' => '2027-01-01', 'to' => '2027-04-03'])->assertHasNoErrors();
        $this->calling(ListCalendarEntriesTool::class, ['from' => '01/02/2027'])->assertHasErrors();
    }

    public function test_an_outsider_learns_nothing_of_a_calendar_for_members(): void
    {
        $entry = $this->entry(['repeats' => 'week']);
        $outsider = Member::factory()->create();
        $id = $entry->getKey();

        foreach ([
            [ListCalendarEntriesTool::class, ['group_id' => $this->group->getKey()]], [ListCalendarEntriesTool::class, ['group_id' => 999999]],
            [ReadCalendarEntryTool::class, ['entry_id' => $id]], [ReadCalendarEntryTool::class, ['entry_id' => 999999]],
            [AddCalendarEntryTool::class, ['group_id' => $this->group->getKey(), 'title' => 'x', 'date' => '2027-01-05']],
            [EditCalendarEntryTool::class, ['entry_id' => $id, 'title' => 'x']], [EditCalendarEntryTool::class, ['entry_id' => 999999, 'title' => 'x']],
            [EditCalendarEntryTool::class, ['entry_id' => $id, 'only_day' => '2027-01-12', 'title' => 'x']],
            [SkipCalendarDayTool::class, ['entry_id' => $id, 'day' => '2027-01-12']],
            [DeleteCalendarEntryTool::class, ['entry_id' => $id]],
        ] as [$tool, $arguments]) {
            $this->calling($tool, $arguments, $outsider)->assertHasErrors([self::REFUSED]);
        }
        $this->assertEquals($entry->fresh()->getAttributes(), GroupCalendarEntry::sole()->getAttributes());
    }

    public function test_where_only_the_administrators_post_a_member_reads_and_does_not_write(): void
    {
        $this->group->forceFill(['topic_post_authority' => TopicPostAuthority::AdminsOnly])->save();
        $id = $this->entry()->getKey();

        $this->calling(ReadCalendarEntryTool::class, ['entry_id' => $id])->assertHasNoErrors();
        $this->calling(AddCalendarEntryTool::class, ['group_id' => $this->group->getKey(), 'title' => 'x', 'date' => '2027-01-05'])->assertHasErrors([self::REFUSED]);
        $this->calling(EditCalendarEntryTool::class, ['entry_id' => $id, 'title' => 'x'])->assertHasErrors([self::REFUSED]);
        $this->calling(DeleteCalendarEntryTool::class, ['entry_id' => $id])->assertHasErrors([self::REFUSED]);
        $this->assertDatabaseCount('group_calendar_entries', 1);
    }

    public function test_an_ai_account_adds_an_entry_that_repeats(): void
    {
        $ai = Member::factory()->aiAccount()->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $ai->getKey()]);

        $got = $this->answer($this->calling(AddCalendarEntryTool::class, [
            'group_id' => $this->group->getKey(), 'title' => '  Practice ', 'date' => '2027-01-20', 'start_time' => '19:00', 'end_time' => '21:00',
            'place' => 'Hall', 'note' => '', 'repeats' => 'month_weekday', 'repeats_until' => '2027-04-30',
        ], $ai));

        $this->assertTrue($got['added']);
        $this->assertSame(
            ['Practice', '2027-01-20', '2027-01-20', '19:00', '21:00', 'Hall', null, ['2027-01-20', '2027-02-17', '2027-03-17', '2027-04-21'], $ai->getKey(), true, null],
            array_map(fn (string $key): mixed => $got['entry'][$key], ['title', 'date', 'endDate', 'startTime', 'endTime', 'place', 'note', 'comingDays', 'authorId', 'authorIsAi', 'editorId']),
        );
    }

    /** @param  array<string, mixed>  $arguments */
    #[DataProvider('impossible')]
    public function test_what_the_form_refuses_is_refused(array $arguments): void
    {
        $this->calling(AddCalendarEntryTool::class, ['group_id' => $this->group->getKey(), 'title' => 'x', 'date' => '2027-01-05', ...$arguments])->assertHasErrors();
        $this->assertDatabaseCount('group_calendar_entries', 0);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function impossible(): iterable
    {
        yield 'blank title' => [['title' => ' ']];
        yield 'title not text' => [['title' => ['x']]];
        yield 'no such day' => [['date' => '2027-02-30']];
        yield 'day not text' => [['date' => 20270105]];
        yield 'end before start' => [['end_date' => '2027-01-04']];
        yield 'over a year' => [['end_date' => '2028-02-01']];
        yield 'end time alone' => [['end_time' => '10:00']];
        yield 'end time before start time' => [['start_time' => '10:00', 'end_time' => '09:00']];
        yield 'loose time' => [['start_time' => '9:00']];
        yield 'an argument by the name of the answers' => [['endDate' => '2027-01-06']];
        yield 'unknown rhythm' => [['repeats' => 'day']];
        yield 'rhythm not text' => [['repeats' => ['week']]];
        yield 'longer than its rhythm' => [['repeats' => 'week', 'end_date' => '2027-01-12']];
        yield 'last day without a rhythm' => [['repeats_until' => '2027-02-05']];
    }

    public function test_a_talk_message_makes_one_entry(): void
    {
        $message = $this->say($this->group, $this->memberOf($this->group), 'Dinner on 1/9 at 19:00?');
        $arguments = ['group_id' => $this->group->getKey(), 'title' => 'Dinner', 'date' => '2027-01-09', 'talk_message_id' => $message->getKey()];

        $first = $this->answer($this->calling(AddCalendarEntryTool::class, $arguments));
        $again = $this->answer($this->calling(AddCalendarEntryTool::class, [...$arguments, 'title' => 'Another']));

        $this->assertSame([true, false], [$first['added'], $again['added']]);
        $this->assertSame($first['entry'], $again['entry']);
        $this->assertSame($message->getKey(), $first['entry']['talkMessageId']);

        $read = fn (): array => $this->answer($this->calling(ReadTalkMessagesTool::class, ['group_id' => $this->group->getKey()]))['messages'][0]['calendarEntry'] ?? [];
        $this->assertSame(['entryId' => $first['entry']['entryId'], 'title' => 'Dinner', 'day' => '2027-01-09'], $read());
        $this->setSnsSetting(Feature::GroupCalendar->settingKey(), false);
        $this->assertSame([], $read());
        $this->setSnsSetting(Feature::GroupCalendar->settingKey(), true);

        $elsewhere = $this->say($this->group(), $this->member, 'Hi');
        $this->calling(AddCalendarEntryTool::class, [...$arguments, 'talk_message_id' => $elsewhere->getKey()])->assertHasErrors([self::REFUSED]);
        $this->setSnsSetting(Feature::GroupTalk->settingKey(), false);
        $this->calling(AddCalendarEntryTool::class, [...$arguments, 'talk_message_id' => $this->say($this->group, $this->member, 'x')->getKey()])->assertHasErrors([self::REFUSED]);
        $this->assertDatabaseCount('group_calendar_entries', 1);
    }

    /**
     * @param  array<string, mixed>  $sent
     * @param  array<string, mixed>  $changed
     */
    #[DataProvider('changes')]
    public function test_an_edit_changes_what_it_is_sent_and_what_hangs_on_it(array $sent, array $changed): void
    {
        $id = $this->entry([
            'title' => 'Camp', 'start_date' => '2027-01-05', 'end_date' => '2027-01-07', 'start_time' => '09:00', 'end_time' => '17:00',
            'place' => 'Lake', 'note' => 'Bring food', 'repeats' => 'year', 'repeats_until' => '2030-01-31', 'skipped_days' => ['2028-01-05'],
        ])->getKey();
        $before = $this->answer($this->calling(ReadCalendarEntryTool::class, ['entry_id' => $id]))['entry'];

        $after = $this->answer($this->calling(EditCalendarEntryTool::class, ['entry_id' => $id, ...$sent]))['entry'];

        unset($before['comingDays'], $after['comingDays'], $before['editorName'], $after['editorName']);
        $this->assertSame([...$before, 'editorId' => $this->member->getKey(), 'editorIsAi' => false, ...$changed], $after);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function changes(): iterable
    {
        yield 'the place' => [['place' => 'Hill'], ['place' => 'Hill']];
        yield 'the day keeps the length' => [['date' => '2027-01-30'], ['date' => '2027-01-30', 'endDate' => '2027-02-01', 'skippedDays' => []]];
        yield 'one day elsewhere' => [['date' => '2027-01-30', 'end_date' => null], ['date' => '2027-01-30', 'endDate' => '2027-01-30', 'skippedDays' => []]];
        yield 'one day' => [['end_date' => null], ['endDate' => '2027-01-05']];
        yield 'the whole day' => [['start_time' => null], ['startTime' => null, 'endTime' => null]];
        yield 'no end time' => [['end_time' => ''], ['endTime' => null]];
        yield 'once' => [['repeats' => null], ['repeats' => null, 'repeatsUntil' => null, 'skippedDays' => []]];
        yield 'no last day' => [['repeats_until' => null], ['repeatsUntil' => null]];
        yield 'no note' => [['note' => null], ['note' => null]];
    }

    public function test_a_color_is_picked_kept_and_taken_away(): void
    {
        $made = $this->answer($this->calling(AddCalendarEntryTool::class, ['group_id' => $this->group->getKey(), 'title' => 'Dentist', 'date' => '2027-01-05', 'color' => 'teal']))['entry'];
        $edit = fn (array $sent): ?string => $this->answer($this->calling(EditCalendarEntryTool::class, ['entry_id' => $made['entryId'], ...$sent]))['entry']['color'];

        $this->assertSame(['teal', 'teal', 'red', null], [$made['color'], $edit(['title' => 'Doctor']), $edit(['color' => 'red']), $edit(['color' => null])]);
        $this->calling(EditCalendarEntryTool::class, ['entry_id' => $made['entryId'], 'color' => 'black'])->assertHasErrors();
    }

    public function test_an_edit_that_leaves_something_impossible_changes_nothing(): void
    {
        $entry = $this->entry(['start_time' => '09:00', 'end_time' => '10:00']);
        $id = $entry->getKey();

        foreach ([['start_time' => '11:00'], ['title' => null], ['date' => null], ['date' => 'soon'], ['date' => 5], ['repeats_until' => '2027-03-01'], ['start_time' => null, 'end_time' => '10:00'], ['date' => '2199-12-31', 'end_date' => '2200-01-01']] as $sent) {
            $this->calling(EditCalendarEntryTool::class, ['entry_id' => $id, ...$sent])->assertHasErrors();
        }
        $this->calling(EditCalendarEntryTool::class, ['entry_id' => $id])->assertHasErrors(['Nothing to change was sent.'])->assertDontSee('skip-calendar-day');
        $this->assertEquals($entry->fresh()->getAttributes(), GroupCalendarEntry::sole()->getAttributes());
        $this->assertNull($entry->fresh()->editor_id);
    }

    public function test_an_edit_is_put_over_the_entry_as_it_is_under_the_lock(): void
    {
        $stale = $this->entry(['title' => 'Old', 'place' => 'Here']);
        GroupCalendarEntry::whereKey($stale->getKey())->update(['title' => 'New']);

        $now = app(UpdateCalendarEntry::class)($this->member, $stale, fn (GroupCalendarEntry $entry): CalendarEntryData => new CalendarEntryData($entry->title, '2027-01-05', '2027-01-05', place: 'There'));

        $this->assertSame(['New', 'There'], [$now->title, $now->place]);
        GroupCalendarEntry::query()->delete();
        $this->assertNull(app(UpdateCalendarEntry::class)($this->member, $stale, fn (): CalendarEntryData => self::fail('Nothing to make it from.')));
    }

    public function test_a_day_is_taken_out_and_the_last_one_takes_the_entry(): void
    {
        $id = $this->entry(['repeats' => 'week', 'repeats_until' => '2027-01-12'])->getKey();

        foreach ([1, 2] as $_) {
            $got = $this->answer($this->calling(SkipCalendarDayTool::class, ['entry_id' => $id, 'day' => '2027-01-12']));
            $this->assertSame([false, ['2027-01-12'], ['2027-01-05']], [$got['deleted'], $got['entry']['skippedDays'], $got['entry']['comingDays']]);
        }
        $this->calling(SkipCalendarDayTool::class, ['entry_id' => $id, 'day' => '2027-01-06'])->assertHasErrors(['does not begin on that day']);

        $this->assertTrue($this->answer($this->calling(SkipCalendarDayTool::class, ['entry_id' => $id, 'day' => '2027-01-05']))['deleted']);
        $this->assertDatabaseCount('group_calendar_entries', 0);
    }

    public function test_an_edit_of_only_one_day_leaves_the_others(): void
    {
        $id = $this->entry(['title' => 'Practice', 'start_time' => '19:00', 'end_time' => '21:00', 'place' => 'Hall', 'repeats' => 'week'])->getKey();
        $edit = fn (array $sent): TestResponse => $this->calling(EditCalendarEntryTool::class, ['entry_id' => $id, ...$sent]);

        $own = $this->answer($edit(['only_day' => '2027-01-12', 'date' => '2027-01-14', 'start_time' => '18:00']))['entry'];
        $this->assertNotSame($id, $own['entryId']);
        $this->assertSame(['2027-01-14', '2027-01-14', '18:00', '21:00', 'Hall', null], array_map(fn (string $key): mixed => $own[$key], ['date', 'endDate', 'startTime', 'endTime', 'place', 'repeats']));
        $this->assertSame(['2027-01-12'], $this->answer($this->calling(ReadCalendarEntryTool::class, ['entry_id' => $id]))['entry']['skippedDays']);

        $edit(['only_day' => '2027-01-12', 'title' => 'x'])->assertHasErrors([__('This day is no longer among the repeats. Someone may have changed it.')]);
        $edit(['only_day' => '2027-01-19', 'repeats' => null])->assertHasErrors(['does not repeat']);
        $edit(['only_day' => 'soon', 'title' => 'x'])->assertHasErrors();
        $edit(['only_day' => '2027-01-19'])->assertHasErrors(['Nothing to change was sent. To leave that day out, use skip-calendar-day.']);
        $this->assertDatabaseCount('group_calendar_entries', 2);
        // A client that sends a blank for what it leaves out means every day.
        $this->assertSame([$id, 'All'], [($all = $this->answer($edit(['only_day' => '', 'title' => 'All']))['entry'])['entryId'], $all['title']]);
    }

    public function test_an_entry_that_is_once_is_not_skipped(): void
    {
        $id = $this->entry()->getKey();

        $this->calling(SkipCalendarDayTool::class, ['entry_id' => $id, 'day' => '2027-01-05'])->assertHasErrors(['does not repeat']);
        $this->assertDatabaseCount('group_calendar_entries', 1);
    }

    public function test_an_entry_of_another_member_is_deleted_and_answered_whole(): void
    {
        $id = $this->entry(['title' => 'Practice', 'note' => 'Bring shoes'])->getKey();

        $got = $this->answer($this->calling(DeleteCalendarEntryTool::class, ['entry_id' => $id]));

        $this->assertSame([$id, 'Practice', 'Bring shoes'], [$got['deleted']['entryId'], $got['deleted']['title'], $got['deleted']['note']]);
        $this->assertDatabaseCount('group_calendar_entries', 0);
        $this->calling(DeleteCalendarEntryTool::class, ['entry_id' => $id])->assertHasErrors([self::REFUSED]);
    }

    public function test_the_arguments_that_null_takes_away_admit_null(): void
    {
        $edit = app(EditCalendarEntryTool::class)->toArray()['inputSchema']['properties'];

        $this->assertSame(['string', 'null'], $edit['repeats']['type']);
        $this->assertContains(null, $edit['repeats']['enum']);
        $this->assertNotContains(null, app(AddCalendarEntryTool::class)->toArray()['inputSchema']['properties']['repeats']['enum']);
    }

    public function test_a_blank_is_what_was_left_out(): void
    {
        $read = fn (array $sent): array => $this->answer($this->calling(ListCalendarEntriesTool::class, $sent));
        $this->entry();

        $this->assertSame($read([]), $read(['group_id' => '', 'from' => ' ', 'to' => '']));
        $this->assertCount(1, $read(['from' => '2027-01-01', 'to' => ''])['entries']);
    }

    public function test_an_end_that_leaves_no_day_is_refused(): void
    {
        $id = $this->entry(['repeats' => 'week', 'skipped_days' => ['2027-01-05']])->getKey();

        $this->calling(EditCalendarEntryTool::class, ['entry_id' => $id, 'repeats_until' => '2027-01-10'])->assertHasErrors([__('No day would be left before this end.')]);
        $this->calling(EditCalendarEntryTool::class, ['entry_id' => $id, 'repeats_until' => '2027-01-12'])->assertHasNoErrors();
    }

    public function test_the_coming_days_reach_past_the_years_left_out(): void
    {
        $id = $this->entry(['repeats' => 'year', 'skipped_days' => array_map(fn (int $year): string => "{$year}-01-05", range(2027, 2032))])->getKey();

        $this->assertSame('2033-01-05', $this->answer($this->calling(ReadCalendarEntryTool::class, ['entry_id' => $id]))['entry']['comingDays'][0]);
    }

    public function test_a_deletion_answers_the_entry_as_it_was_when_it_went(): void
    {
        $stale = $this->entry(['title' => 'Old']);
        GroupCalendarEntry::whereKey($stale->getKey())->update(['title' => 'New']);

        $this->assertSame('New', app(DeleteCalendarEntry::class)($this->member, $stale)?->title);
        $this->assertNull(app(DeleteCalendarEntry::class)($this->member, $stale));
    }

    public function test_an_entry_without_a_group_is_the_members_own_and_reaches_nobody_else(): void
    {
        $added = $this->answer($this->calling(AddCalendarEntryTool::class, ['title' => 'Dentist', 'date' => '2027-01-07']))['entry'];
        $this->assertNull($added['groupId']);
        $id = $added['entryId'];

        $other = $this->memberOf($this->group);
        $this->assertSame([$id], array_column($this->answer($this->calling(ListCalendarEntriesTool::class))['entries'], 'entryId'));
        $this->assertSame([], $this->answer($this->calling(ListCalendarEntriesTool::class, ['group_id' => $this->group->getKey()]))['entries']);
        $this->assertSame([], $this->answer($this->calling(ListCalendarEntriesTool::class, as: $other))['entries']);
        foreach ([[ReadCalendarEntryTool::class, []], [EditCalendarEntryTool::class, ['title' => 'Mine']], [SkipCalendarDayTool::class, ['day' => '2027-01-07']], [DeleteCalendarEntryTool::class, []]] as [$tool, $more]) {
            $this->calling($tool, ['entry_id' => $id, ...$more], $other)->assertHasErrors([self::REFUSED]);
        }

        $this->answer($this->calling(EditCalendarEntryTool::class, ['entry_id' => $id, 'title' => 'Dentist, noon']));
        $this->answer($this->calling(DeleteCalendarEntryTool::class, ['entry_id' => $id]));
        $this->assertDatabaseCount('group_calendar_entries', 0);
    }

    /** An AI takes the year of "7 January" wrong, reads an empty January long past and says that nothing is planned. */
    public function test_days_that_are_over_are_said_to_be(): void
    {
        $read = fn (string $from, string $to): ?string => $this->answer($this->calling(ListCalendarEntriesTool::class, ['from' => $from, 'to' => $to]))['note'];
        $this->assertSame('These days are over: today is 2026-12-26. If the coming ones were meant, call again with from=2027-01-01 and to=2027-01-31.', $read('2026-01-01', '2026-01-31'));
        $this->assertNull($read('2026-12-01', '2026-12-26'));
        // Last week may well be what was asked for.
        $this->assertSame('These days are over: today is 2026-12-26.', $read('2026-12-14', '2026-12-20'));
        $this->assertStringEndsWith('from=2026-12-27 and to=2027-01-05.', (string) $read('2025-12-27', '2026-01-05'));
        // Two years off, which year was meant is anybody's guess.
        $this->assertSame('These days are over: today is 2026-12-26.', $read('2025-01-01', '2025-01-31'));

        $add = fn (string $date, array $more = []): ?string => $this->answer($this->calling(AddCalendarEntryTool::class, ['title' => 'Dentist', 'date' => $date, ...$more]))['note'];
        $this->assertSame('These days are over: today is 2026-12-26. If the coming ones were meant, set it right with edit-calendar-entry, date=2027-01-07.', $add('2026-01-07'));
        $this->assertStringStartsWith('These days are over', (string) $add('2026-01-07', ['group_id' => $this->group->getKey()]));
        $this->assertNull($add('2026-12-26'));
        // Moved a year on, it would begin after its last day of repeating.
        $this->assertSame('These days are over: today is 2026-12-26.', $add('2026-01-07', ['repeats' => 'week', 'repeats_until' => '2026-03-25']));
        // Still under way, and one whose next day is ahead.
        $this->assertNull($add('2026-12-25', ['end_date' => '2026-12-28']));
        $this->assertNull($add('1980-03-05', ['repeats' => 'year']));
    }

    public function test_an_ai_account_keeps_no_entry_of_its_own(): void
    {
        $ai = Member::factory()->aiAccount($this->member)->create();

        $this->calling(AddCalendarEntryTool::class, ['title' => 'Dentist', 'date' => '2027-01-07'], $ai)->assertHasErrors(['Send group_id']);
        $this->assertDatabaseCount('group_calendar_entries', 0);
    }
}
