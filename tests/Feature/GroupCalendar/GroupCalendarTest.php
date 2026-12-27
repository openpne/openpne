<?php

declare(strict_types=1);

namespace Tests\Feature\GroupCalendar;

use App\Features\GroupCalendar\Actions\UpdateCalendarEntry;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\EntryColor;
use App\Features\GroupCalendar\Queries\CalendarItems;
use App\Features\GroupCalendar\Repeat;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\OwnEventParts;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupEventWait;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GroupCalendarTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default', 'app.timezone' => 'Asia/Tokyo']);
        date_default_timezone_set('Asia/Tokyo');
        $this->travelTo('2026-12-26 10:00:00'); // a Saturday
        $this->group = Group::factory()->create(['name' => 'Home']);
        $this->member = $this->join($this->group);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set('UTC');
        parent::tearDown();
    }

    private function join(Group $group, ?Member $member = null, string $role = 'member'): Member
    {
        $member ??= Member::factory()->create();
        GroupMember::factory()->{$role}()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    /** @param  array<string, mixed>  $sent */
    private function add(array $sent = [], ?Member $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->member)->post($this->url(), $sent + ['title' => 'Piano', 'start' => '2027-01-07', 'end' => '2027-01-07', 'time' => '17:30']);
    }

    private function url(?GroupCalendarEntry $entry = null, string $what = ''): string
    {
        return "/groups/{$this->group->getKey()}/calendar".($entry === null ? '' : "/{$entry->getKey()}/{$what}");
    }

    private function entry(array $with = []): GroupCalendarEntry
    {
        return GroupCalendarEntry::factory()->create($with + ['group_id' => $this->group->getKey(), 'member_id' => $this->member->getKey()]);
    }

    public function test_an_entry_stands_on_the_day_and_at_the_time_it_was_written_for(): void
    {
        $this->add()->assertRedirect($this->url());

        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page
            ->component('group/calendar/index')
            ->where('entries.0.title', 'Piano')
            ->where('entries.0.start', '2027-01-07')
            ->where('entries.0.end', '2027-01-07')
            ->where('entries.0.time', '17:30')
            ->where('entries.0.endTime', null)
            ->where('entries.0.author.id', $this->member->getKey())
            ->where('entries.0.editor', null)
            ->where('added.title', 'Piano'));
        $this->assertDatabaseHas('group_calendar_entries', ['start_date' => '2027-01-07 00:00:00']);
        // Said once.
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('added', null));
    }

    public function test_the_page_opens_on_five_weeks_from_this_one_and_turns_to_whole_months(): void
    {
        $shows = fn (string $query, string $from, string $to, ?string $month) => $this->actingAs($this->member)->get($this->url().$query)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('window.from', $from)->where('window.to', $to)->where('window.month', $month));

        $shows('', '2026-12-20', '2027-01-23', null);
        $shows('?month=2027-02', '2027-01-31', '2027-03-06', '2027-02');
        foreach (['?month=2027-13', '?month=99999-01', '?month[]=2027-01', '?month=2027-1'] as $wrong) {
            $shows($wrong, '2026-12-20', '2027-01-23', null);
        }

        // What a link to one entry asks for.
        $shows('?day=2027-02-14', '2027-01-31', '2027-03-06', '2027-02');
        $this->get($this->url().'?day=2027-02-14')->assertInertia(fn (AssertableInertia $page) => $page->where('window.day', '2027-02-14'));
        foreach (['?day=2027-02-30', '?day[]=2027-02-14', '?day=9999-01-01', '?day=0000-00-00'] as $wrong) {
            $shows($wrong, '2026-12-20', '2027-01-23', null);
        }
    }

    public function test_the_site_day_decides_the_first_week_and_not_the_day_in_utc(): void
    {
        $this->travelTo('2026-12-27 00:30:00');

        $this->actingAs($this->member)->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('window.from', '2026-12-27'));
    }

    public function test_the_weeks_hold_what_reaches_into_them_and_nothing_else(): void
    {
        $this->entry(['title' => 'over', 'start_date' => '2026-12-19', 'end_date' => '2026-12-19']);
        $this->entry(['title' => 'from before', 'start_date' => '2026-01-01', 'end_date' => '2026-12-20']);
        $this->entry(['title' => 'last day', 'start_date' => '2027-01-23', 'end_date' => '2027-02-10']);
        $this->entry(['title' => 'after', 'start_date' => '2027-01-24', 'end_date' => '2027-01-24']);
        GroupCalendarEntry::factory()->create(['title' => 'elsewhere']);

        $this->actingAs($this->member)->get($this->url())
            ->assertInertia(fn (AssertableInertia $page) => $page->where('entries', fn ($entries) => $entries->pluck('title')->all() === ['from before', 'last day']));
    }

    public function test_the_events_of_the_group_stand_in_its_calendar_while_the_unit_is_on(): void
    {
        $event = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'Hike', 'open_date' => '2027-01-10', 'open_time' => '09:00', 'area' => 'Station']);

        $this->actingAs($this->member)->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page
            ->where('events', [['id' => $event->getKey(), 'groupId' => $this->group->getKey(), 'title' => 'Hike', 'start' => '2027-01-10', 'time' => '09:00', 'place' => 'Station', 'part' => null]]));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEventEnabled, false);
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('events', []));
    }

    public function test_the_calendar_of_every_group_holds_those_the_member_is_in(): void
    {
        $other = Group::factory()->create(['name' => 'Club']);
        $this->join($other, $this->member);
        $this->entry(['title' => 'at home']);
        GroupCalendarEntry::factory()->create(['title' => 'at the club', 'group_id' => $other->getKey()]);
        GroupCalendarEntry::factory()->create(['title' => 'open to read, not joined']);

        $this->actingAs($this->member)->get('/calendar')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('group/calendar/index')
            ->where('group', null)
            ->where('groups', fn ($groups) => $groups->pluck('name')->all() === ['Club', 'Home'])
            ->where('entries', fn ($entries) => $entries->pluck('title')->all() === ['at home', 'at the club']));
    }

    public function test_the_calendar_of_every_group_opens_for_a_member_of_none(): void
    {
        $this->actingAs(Member::factory()->create())->get('/calendar')
            ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('groups', [])->where('entries', []));
    }

    public function test_any_member_may_change_an_entry_and_the_page_says_who_did(): void
    {
        $entry = $this->entry(['start_date' => '2027-01-07', 'end_date' => '2027-01-07', 'place' => 'Hall']);
        $other = $this->join($this->group);

        $sent = ['title' => 'Piano', 'start' => '2027-01-08', 'end' => '2027-01-09', 'time' => '10:00', 'endTime' => '09:00', 'place' => '', 'note' => 'Bring the book'];
        $this->actingAs($other)->post($this->url($entry, 'edit'), $sent)->assertSessionHasNoErrors()->assertRedirect($this->url());

        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page
            ->where('entries.0.start', '2027-01-08')->where('entries.0.end', '2027-01-09')
            ->where('entries.0.place', null)->where('entries.0.note', 'Bring the book')
            ->where('entries.0.author.id', $this->member->getKey())
            ->where('entries.0.editor.id', $other->getKey()));

        // Saved as it stands, it goes on naming who changed it.
        $this->actingAs($this->member)->post($this->url($entry, 'edit'), $sent);
        $this->assertSame($other->getKey(), $entry->refresh()->editor_id);
    }

    public function test_any_member_may_delete_an_entry_and_a_second_press_is_no_error(): void
    {
        $entry = $this->entry();
        $other = $this->join($this->group);

        $this->actingAs($other)->post($this->url($entry, 'delete'))->assertRedirect($this->url());
        $this->assertModelMissing($entry);
        $this->post($this->url($entry, 'delete'))->assertRedirect($this->url());
        $this->post($this->url($entry, 'edit'), ['title' => 'x', 'start' => '2027-01-08', 'end' => '2027-01-08'])->assertSessionHasErrors('title');
    }

    public function test_an_entry_is_reached_only_through_its_own_group(): void
    {
        $theirs = GroupCalendarEntry::factory()->create();

        $this->actingAs($this->member)->post($this->url($theirs, 'delete'));
        $this->post($this->url($theirs, 'edit'), ['title' => 'x', 'start' => '2027-01-08', 'end' => '2027-01-08'])->assertSessionHasErrors('title');

        $this->assertModelExists($theirs);
    }

    public function test_someone_outside_the_group_reads_an_open_calendar_and_writes_in_none(): void
    {
        $entry = $this->entry();
        $outsider = Member::factory()->create();

        $this->actingAs($outsider)->get($this->url())->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('groups.0.canWrite', false)->has('entries', 1));
        $this->add(['title' => ''], $outsider)->assertNotFound();
        $this->post($this->url($entry, 'edit'), [])->assertNotFound();
        $this->post($this->url($entry, 'delete'))->assertNotFound();
        $this->assertModelExists($entry);

        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->get($this->url())->assertNotFound();
    }

    public function test_the_page_says_the_year_of_the_first_thing_planned_whose_calendar_it_is(): void
    {
        $first = fn (string $url): ?int => $this->actingAs($this->member)->get($url)->assertOk()->inertiaProps('firstYear');
        $this->entry(['start_date' => '1951-09-14', 'end_date' => '1951-09-14', 'repeats' => Repeat::Year]);
        $this->assertNull($first($this->url()));

        $this->entry(['start_date' => '2024-03-01', 'end_date' => '2024-03-01']);
        $this->entry(['start_date' => '2023-03-01', 'end_date' => '2023-03-01', 'repeats' => Repeat::Week]);
        GroupCalendarEntry::factory()->create(['group_id' => null, 'owner_id' => $this->member->getKey(), 'member_id' => $this->member->getKey(), 'start_date' => '2021-01-01', 'end_date' => '2021-01-01']);
        GroupCalendarEntry::factory()->create(['group_id' => Group::factory()->create()->getKey(), 'start_date' => '2019-01-01', 'end_date' => '2019-01-01']);
        $this->assertSame(2023, $first($this->url()));
        $this->assertSame(2021, $first('/calendar'));

        GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'open_date' => '2020-05-05']);
        $this->assertSame(2020, $first($this->url()));
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEventEnabled, false);
        $this->assertSame(2023, $first($this->url()));
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get($this->url())->assertRedirect('/login');
        $this->get('/calendar')->assertRedirect('/login');
    }

    public function test_a_group_where_only_the_admin_posts_has_a_calendar_only_the_admin_writes(): void
    {
        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $admin = $this->join($this->group, role: 'admin');

        $this->add()->assertNotFound();
        $this->add([], $admin)->assertRedirect();
        $this->assertDatabaseCount('group_calendar_entries', 1);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refused(): array
    {
        return [
            'no name' => [['title' => '　'], 'title'],
            'a long name' => [['title' => str_repeat('あ', 201)], 'title'],
            'no day' => [['start' => ''], 'start'],
            'a day that is none' => [['start' => '2027-02-30'], 'start'],
            'a year of five digits' => [['start' => '12027-01-07', 'end' => '12027-01-07'], 'start'],
            'a year out of reach' => [['start' => '2207-01-20', 'end' => '2207-01-20'], 'end'],
            'an end before the start' => [['end' => '2027-01-06'], 'end'],
            'more than a year' => [['end' => '2028-01-08'], 'end'],
            'a time that is none' => [['time' => '25:00'], 'time'],
            'an end with no start time' => [['time' => '', 'endTime' => '18:00'], 'endTime'],
            'an end time before the start' => [['endTime' => '17:30'], 'endTime'],
            'a list for a name' => [['title' => ['x']], 'title'],
            'a color that is none' => [['color' => 'black'], 'color'],
            'a list for a color' => [['color' => ['red']], 'color'],
            'a long note' => [['note' => str_repeat('あ', 2001)], 'note'],
        ];
    }

    /** @param  array<string, mixed>  $sent */
    #[DataProvider('refused')]
    public function test_what_cannot_be_an_entry_is_refused(array $sent, string $field): void
    {
        $this->add($sent)->assertSessionHasErrors($field);
        $this->assertDatabaseCount('group_calendar_entries', 0);
    }

    public function test_the_longest_entry_is_found_on_its_last_day(): void
    {
        $this->add(['start' => '2026-01-01', 'end' => '2027-01-01', 'time' => ''])->assertSessionHasNoErrors();

        $this->get($this->url().'?month=2027-01')->assertInertia(fn (AssertableInertia $page) => $page->has('entries', 1));
    }

    public function test_an_entry_goes_back_to_the_page_it_was_sent_from_and_to_no_other_site(): void
    {
        $this->from(url('/calendar?month=2027-01'))->add()->assertRedirect(url('/calendar?month=2027-01'));
        $this->from('https://elsewhere.example/')->add()->assertRedirect($this->url());
    }

    public function test_a_withdrawn_member_leaves_the_entry_to_the_group(): void
    {
        // The site's first member cannot withdraw.
        $leaver = $this->join($this->group);
        $entry = $this->entry(['member_id' => $leaver->getKey(), 'editor_id' => $leaver->getKey()]);
        app(WithdrawMember::class)($leaver);

        $this->assertNull($entry->refresh()->member_id);
        $this->actingAs($this->member)->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('entries.0.author', null)->where('entries.0.editor', null));
    }

    public function test_past_the_most_the_page_says_that_some_are_missing(): void
    {
        GroupCalendarEntry::factory()->count(CalendarItems::MOST)->create(['group_id' => $this->group->getKey(), 'member_id' => $this->member->getKey()]);
        $this->actingAs($this->member)->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->has('entries', CalendarItems::MOST)->where('cut', false));

        $this->entry();
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->has('entries', CalendarItems::MOST)->where('cut', true));
    }

    public function test_the_reads_do_not_grow_with_the_groups_or_the_entries(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->member)->get('/calendar')->assertOk();

            return count(DB::getQueryLog());
        };
        $this->entry();
        $count();
        $few = $count();
        foreach (Group::factory()->count(5)->create() as $group) {
            $this->join($group, $this->member);
            GroupCalendarEntry::factory()->count(3)->create(['group_id' => $group->getKey()]);
        }

        $this->assertSame($few, $count());
    }

    public function test_on_classic_the_address_leads_to_the_group(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);

        $this->actingAs($this->member)->get($this->url())->assertRedirect("/groups/{$this->group->getKey()}");
    }

    public function test_photos_do_not_open_for_a_group_that_has_only_a_calendar(): void
    {
        foreach ([SnsSettingKey::FeatureGroupEventEnabled, SnsSettingKey::FeatureGroupTopicEnabled, SnsSettingKey::FeatureGroupTalkEnabled] as $switch) {
            $this->setSnsSetting($switch, false);
        }

        $this->actingAs($this->member)->get($this->url())->assertOk();
        $this->get("/groups/{$this->group->getKey()}/photos")->assertNotFound();
    }

    public function test_the_group_page_names_the_next_three_and_nothing_gone_by(): void
    {
        $this->entry(['title' => 'gone', 'start_date' => '2026-12-25', 'end_date' => '2026-12-25']);
        $this->entry(['title' => 'late', 'start_date' => '2026-12-30', 'end_date' => '2026-12-30', 'start_time' => '19:00']);
        $this->entry(['title' => 'a whole season', 'start_date' => '2026-11-01', 'end_date' => '2027-03-31', 'start_time' => null]);
        // Of those under way the one that ends first, and only one.
        $this->entry(['title' => 'under way', 'start_date' => '2026-12-24', 'end_date' => '2026-12-27', 'start_time' => null]);
        $this->entry(['title' => 'early', 'start_date' => '2026-12-30', 'end_date' => '2026-12-30', 'start_time' => '08:00']);
        $this->entry(['title' => 'fourth', 'start_date' => '2027-01-05', 'end_date' => '2027-01-05']);

        $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('upcoming.entries', fn ($entries) => $entries->pluck('title')->all() === ['under way', 'early', 'late', 'fourth'])
            ->where('upcoming.events', []));

        $this->setSnsSetting(SnsSettingKey::FeatureGroupCalendarEnabled, false);
        $this->get("/groups/{$this->group->getKey()}")->assertInertia(fn (AssertableInertia $page) => $page->where('upcoming', null));
    }

    /** @return array<string, list<string>> the days each title begins on, as the page is handed them */
    private function shown(string $query = ''): array
    {
        $days = [];
        $this->actingAs($this->member)->get($this->url().$query)->assertInertia(function (AssertableInertia $page) use (&$days): void {
            $days = collect($page->toArray()['props']['entries'])->mapWithKeys(fn (array $entry): array => [$entry['title'] => $entry['days']])->all();
        });

        return $days;
    }

    public function test_an_entry_comes_back_until_its_last_day_and_not_on_one_that_is_skipped(): void
    {
        $this->add(['title' => 'Bins', 'start' => '2026-12-29', 'end' => '2026-12-29', 'repeats' => 'week', 'until' => '2027-01-19'])->assertSessionHasNoErrors();
        $this->add(['title' => 'Camp', 'start' => '2026-12-18', 'end' => '2026-12-21', 'time' => null, 'repeats' => 'month_day'])->assertSessionHasNoErrors();
        // The first camp reaches into the weeks shown from before them.
        $this->assertSame(['Camp' => ['2026-12-18', '2027-01-18'], 'Bins' => ['2026-12-29', '2027-01-05', '2027-01-12', '2027-01-19']], $this->shown());
        $this->assertSame(['Camp' => ['2027-02-18']], $this->shown('?month=2027-02'));

        $bins = GroupCalendarEntry::query()->where('title', 'Bins')->sole();
        $helper = $this->join($this->group);
        // Twice, and a day it does not stand on.
        foreach (['2027-01-05', '2027-01-05', '2027-01-06'] as $day) {
            $this->actingAs($helper)->post($this->url($bins, 'skip'), ['day' => $day])->assertRedirect($this->url());
        }
        $this->assertSame(['2026-12-29', '2027-01-12', '2027-01-19'], $this->shown()['Bins']);
        $this->assertSame([['2027-01-05'], $helper->getKey()], [$bins->refresh()->skipped_days, $bins->editor_id]);

        // Another name keeps the day left out; another day of the week does not.
        $edit = ['title' => 'Bins', 'start' => '2026-12-29', 'end' => '2026-12-29', 'repeats' => 'week'];
        $this->post($this->url($bins, 'edit'), ['title' => 'Bins'] + $edit);
        $this->assertSame(['2026-12-29', '2027-01-12', '2027-01-19'], $this->shown()['Bins']);
        $this->post($this->url($bins, 'edit'), ['start' => '2026-12-30', 'end' => '2026-12-30'] + $edit);
        $this->assertSame(['2026-12-30', '2027-01-06', '2027-01-13', '2027-01-20'], $this->shown()['Bins']);
        $this->post($this->url($bins, 'edit'), ['repeats' => '', 'until' => '2027-01-19'] + $edit);
        $this->assertSame([['2026-12-29'], null], [$this->shown()['Bins'], $bins->refresh()->repeats_until]);
    }

    public function test_an_entry_that_lasts_into_its_next_time_is_refused_and_so_is_an_unknown_rhythm(): void
    {
        $this->add(['end' => '2027-01-13', 'repeats' => 'week'])->assertSessionHasNoErrors();
        $this->add(['end' => '2027-01-14', 'repeats' => 'week'])->assertSessionHasErrors('repeats');
        $this->add(['repeats' => 'daily'])->assertSessionHasErrors('repeats');
        $this->add(['repeats' => ['week']])->assertSessionHasErrors('repeats');
        $this->add(['repeats' => 'week', 'until' => '2027-01-06'])->assertSessionHasErrors('until');
        $this->assertDatabaseCount('group_calendar_entries', 1);
    }

    public function test_a_day_that_begins_at_one_o_clock_counts_as_a_whole_one(): void
    {
        config(['app.timezone' => 'America/Santiago']);
        date_default_timezone_set('America/Santiago');
        $this->travelTo('2026-09-13 10:00:00');
        $this->entry(['title' => 'Trip', 'start_date' => '2026-09-06', 'end_date' => '2026-09-13']);
        $bins = $this->entry(['title' => 'Bins', 'start_date' => '2026-09-06', 'end_date' => '2026-09-06', 'repeats' => 'week', 'repeats_until' => '2026-09-27']);

        $this->assertSame(['Trip' => ['2026-09-06'], 'Bins' => ['2026-09-13', '2026-09-20', '2026-09-27']], $this->shown());
        $this->post($this->url($bins, 'skip'), ['day' => '2026-09-20']);
        $this->assertSame(['2026-09-13', '2026-09-27'], $this->shown()['Bins']);
    }

    public function test_a_form_without_repeats_leaves_them_and_one_that_ends_them_forgets_their_last_day(): void
    {
        $bins = $this->entry(['title' => 'Bins', 'start_date' => '2026-12-29', 'end_date' => '2026-12-29', 'repeats' => 'week', 'repeats_until' => '2027-01-19', 'skipped_days' => ['2027-01-05']]);
        $sent = ['title' => 'Bins', 'start' => '2026-12-29', 'end' => '2026-12-29'];
        $this->actingAs($this->member)->post($this->url($bins, 'edit'), $sent + ['place' => 'Gate'])->assertSessionHasNoErrors();
        $this->assertSame(['Gate', Repeat::Week, ['2027-01-05']], [$bins->refresh()->place, $bins->repeats, $bins->skipped_days]);

        $this->post($this->url($bins, 'edit'), ['start' => '2027-02-02', 'end' => '2027-02-02', 'repeats' => '', 'until' => '2027-01-19'] + $sent)->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$bins->refresh()->repeats, $bins->repeats_until]);
    }

    public function test_an_entry_keeps_the_color_picked_for_it_until_a_form_takes_it_away(): void
    {
        $this->add(['title' => 'Plain'])->assertSessionHasNoErrors();
        $this->assertNull(GroupCalendarEntry::sole()->color);
        $entry = $this->entry(['title' => 'Practice', 'start_date' => '2027-01-05', 'repeats' => 'week', 'color' => 'green']);
        $sent = ['title' => 'Practice', 'start' => '2027-01-05', 'end' => '2027-01-05', 'repeats' => 'week'];

        // A form open since before there were colors sends none.
        $this->actingAs($this->member)->post($this->url($entry, 'edit'), $sent)->assertSessionHasNoErrors();
        $this->assertSame(EntryColor::Green, $entry->refresh()->color);
        $this->get($this->url())->assertInertia(fn (AssertableInertia $page) => $page->where('entries', fn ($entries): bool => collect($entries)->pluck('color', 'title')->sortKeys()->all() === ['Plain' => null, 'Practice' => 'green']));

        $day = ['day' => '2027-01-12', 'start' => '2027-01-12', 'end' => '2027-01-12'] + $sent;
        $this->post($this->url($entry, 'change-day'), ['color' => 'green'] + $day)->assertSessionHasNoErrors();
        $this->assertNull($entry->refresh()->skipped_days);
        $this->post($this->url($entry, 'change-day'), ['color' => 'pink'] + $day)->assertSessionHasNoErrors();
        $this->assertSame([EntryColor::Pink, EntryColor::Green], [GroupCalendarEntry::query()->latest('id')->first()->color, $entry->refresh()->color]);

        $this->post($this->url($entry, 'edit'), ['color' => ''] + $sent)->assertSessionHasNoErrors();
        $this->assertNull($entry->refresh()->color);
    }

    public function test_an_entry_goes_with_the_last_of_its_days_and_its_message_leads_to_the_first_left(): void
    {
        $message = $this->message();
        $sent = ['title' => 'Piano', 'start' => '2027-01-06', 'end' => '2027-01-06', 'repeats' => 'week', 'until' => '2027-01-13'];
        $this->actingAs($this->member)->postJson("/groups/{$this->group->getKey()}/talk/messages/{$message->getKey()}/calendar", $sent)->assertOk();
        $entry = GroupCalendarEntry::sole();
        $inTalk = fn () => $this->getJson("/groups/{$this->group->getKey()}/talk/messages")->json('messages.0.calendarEntry');

        $this->post($this->url($entry, 'skip'), ['day' => '2027-01-06']);
        $this->assertSame(['title' => 'Piano', 'day' => '2027-01-13'], $inTalk());
        $this->post($this->url($entry, 'skip'), ['day' => '2027-01-13']);
        $this->assertModelMissing($entry);
        $this->assertNull($inTalk());
    }

    public function test_one_day_is_changed_and_the_others_stay(): void
    {
        $author = $this->join($this->group);
        $entry = $this->entry(['title' => 'Practice', 'member_id' => $author->getKey(), 'start_date' => '2027-01-05', 'start_time' => '19:00', 'place' => 'Hall', 'repeats' => 'week']);
        $sent = ['day' => '2027-01-12', 'title' => 'Practice', 'start' => '2027-01-12', 'end' => '2027-01-12', 'time' => '19:00', 'place' => 'Hall', 'repeats' => 'week'];

        // Nothing was changed: it goes on repeating.
        $this->actingAs($this->member)->post($this->url($entry, 'change-day'), $sent)->assertSessionHasNoErrors();
        $this->assertNull($entry->fresh()->skipped_days);
        $this->assertDatabaseCount('group_calendar_entries', 1);

        $changed = ['start' => '2027-01-14', 'end' => '2027-01-14', 'time' => '20:00'] + $sent;
        $this->post($this->url($entry, 'change-day'), $changed)->assertSessionHasNoErrors()->assertRedirect($this->url());

        $own = GroupCalendarEntry::query()->whereKeyNot($entry->getKey())->sole();
        $this->assertSame(['2027-01-14', '20:00', 'Hall', null, $author->getKey(), $this->member->getKey()], [$own->start_date->format('Y-m-d'), $own->start_time, $own->place, $own->repeats, $own->member_id, $own->editor_id]);
        $this->assertSame([['2027-01-12'], '19:00', Repeat::Week], [$entry->fresh()->skipped_days, $entry->fresh()->start_time, $entry->fresh()->repeats]);

        // A second press, or a day it never stood on, puts nothing there twice.
        $this->post($this->url($entry, 'change-day'), $changed)->assertSessionHasErrors('title');
        $this->post($this->url($entry, 'change-day'), ['day' => '2027-01-13'] + $changed)->assertSessionHasErrors('title');
        $this->post($this->url($own, 'change-day'), ['day' => '2027-01-14'] + $changed)->assertSessionHasErrors('title');
        $this->post($this->url($entry, 'change-day'), ['day' => '2027-01-19', 'end' => '2027-01-01'] + $changed)->assertSessionHasErrors('end');
        $this->assertDatabaseCount('group_calendar_entries', 2);
        $this->actingAs(Member::factory()->create())->post($this->url($entry, 'change-day'), ['day' => '2027-01-19'] + $changed)->assertNotFound();
        $entry->delete();
        $this->actingAs($this->member)->post($this->url($entry, 'change-day'), ['day' => '2027-01-19'] + $changed)->assertSessionHasErrors('title');
    }

    public function test_a_day_of_several_keeps_its_length_and_the_last_one_changed_takes_the_place_of_the_entry(): void
    {
        $message = GroupMessage::factory()->create(['group_id' => $this->group->getKey()]);
        $entry = $this->entry(['title' => 'Camp', 'start_date' => '2027-01-05', 'end_date' => '2027-01-06', 'repeats' => 'week', 'repeats_until' => '2027-01-05', 'group_message_id' => $message->getKey()]);
        $this->assertSame('2027-01-06', $entry->asOnceOn($entry->start_date)->end_date->format('Y-m-d'));

        $this->actingAs($this->member)->post($this->url($entry, 'change-day'), ['day' => '2027-01-05', 'title' => 'Camp', 'start' => '2027-01-08', 'end' => '2027-01-09'])->assertSessionHasNoErrors();

        $own = GroupCalendarEntry::sole();
        $this->assertNotSame($entry->getKey(), $own->getKey());
        $this->assertSame([$message->getKey(), '2027-01-09'], [(int) $own->group_message_id, $own->end_date->format('Y-m-d')]);
    }

    public function test_the_calendar_and_the_lists_say_which_events_the_viewer_is_in(): void
    {
        $event = fn (string $day, ?int $capacity = null): GroupEvent => GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'open_date' => $day, 'capacity' => $capacity]);
        [$in, $full, $other, $over] = [$event('2027-01-10'), $event('2027-01-11', 1), $event('2027-01-12'), $event('2026-12-22', 1)];
        $in->participants()->attach($this->member);
        foreach ([$full, $over] as $one) {
            $one->participants()->attach($this->join($this->group));
            GroupEventWait::query()->forceCreate(['group_event_id' => $one->getKey(), 'member_id' => $this->member->getKey()]);
        }
        $other->participants()->attach($this->join($this->group));
        $expected = [$in->getKey() => 'in', $full->getKey() => 'waiting', $other->getKey() => null, $over->getKey() => null];

        $parts = fn (string $url, string $prop): array => collect($this->actingAs($this->member)->get($url)->assertOk()->viewData('page')['props'][$prop]['data'] ?? data_get($this->get($url)->viewData('page')['props'], $prop))->pluck('part', 'id')->all();
        $home = "/groups/{$this->group->getKey()}";
        $this->assertEquals($expected, $parts('/calendar?month=2026-12', 'events') + $parts($this->url().'?month=2027-01', 'events'));
        $this->assertEquals($expected, $parts("{$home}/events", 'events'));
        $this->assertEquals($expected, $parts('/events', 'events'));
        $this->assertEquals($expected, $parts($home, 'recentEvents'));
        $this->assertSame('in', $parts($home, 'upcoming.events')[$in->getKey()]);

        // A list of waits costs as many queries as one, and says what the page of each event says.
        $events = GroupEvent::factory()->count(6)->create(['group_id' => $this->group->getKey(), 'open_date' => '2027-01-20', 'capacity' => 1]);
        $slotted = $events->last();
        $slotted->update(['capacity' => null]);
        $slots = [$slotted->slots()->create(['name' => 'Desk', 'capacity' => 1, 'position' => 1]), $slotted->slots()->create(['name' => 'Kitchen', 'capacity' => null, 'position' => 2])];
        foreach ($events as $one) {
            GroupEventWait::query()->forceCreate(['group_event_id' => $one->getKey(), 'member_id' => $this->member->getKey(), 'group_event_slot_id' => $one->is($slotted) ? $slots[0]->getKey() : null]);
        }
        $says = fn (): array => $events->mapWithKeys(fn (GroupEvent $one): array => [$one->getKey() => EventWaitingList::positionOf($one->fresh(), $this->member) === null ? null : 'waiting'])->filter()->all();
        DB::enableQueryLog();
        $this->assertEquals($says(), OwnEventParts::of($this->member, $events));
        DB::flushQueryLog();
        $this->assertCount(6, OwnEventParts::of($this->member, $events));
        $this->assertCount(2, DB::getQueryLog());
        // A place without a limit has nobody waiting, and who has left the group waits for none.
        GroupEventWait::query()->where('group_event_id', $slotted->getKey())->update(['group_event_slot_id' => $slots[1]->getKey()]);
        $this->assertEquals($says(), OwnEventParts::of($this->member, $events));
        $this->assertCount(5, OwnEventParts::of($this->member, $events));
        GroupMember::query()->where('member_id', $this->member->getKey())->delete();
        $this->assertSame([[], []], [$says(), OwnEventParts::of($this->member, $events)]);
    }

    public function test_a_day_taken_out_stays_out_where_the_changed_entry_still_comes_to_it(): void
    {
        $entry = $this->entry(['start_date' => '2027-01-06', 'end_date' => '2027-01-06', 'repeats' => 'week']);
        $move = function (string $day, Repeat $repeats) use ($entry): ?array {
            // Taken out by somebody else since the entry was read.
            GroupCalendarEntry::query()->whereKey($entry->getKey())->update(['start_date' => '2027-01-06', 'repeats' => 'week', 'skipped_days' => '["2027-01-20","2027-01-27"]']);
            app(UpdateCalendarEntry::class)($this->member, $entry, new CalendarEntryData(title: 'x', startDate: $day, endDate: $day, repeats: $repeats));

            return $entry->refresh()->skipped_days;
        };

        $this->assertSame(['2027-01-20', '2027-01-27'], $move('2027-01-13', Repeat::Week));
        $this->assertSame(['2027-01-20'], $move('2027-01-06', Repeat::TwoWeeks));
        $this->assertSame(['2027-01-27'], $move('2027-01-20', Repeat::Week), 'The first day is where it was put.');
        $this->assertNull($move('2027-01-07', Repeat::Week));
    }

    public function test_repeats_that_have_ended_take_no_place_of_those_that_go_on(): void
    {
        $ended = $this->entry(['start_date' => '2026-01-01', 'end_date' => '2026-01-01', 'repeats' => 'week', 'repeats_until' => '2026-12-17'])->getAttributes();
        // By the hundred: SQLite 3.26 takes 999 values at once.
        foreach (range(1, 5) as $_) {
            DB::table('group_calendar_entries')->insert(array_fill(0, 100, array_diff_key($ended, ['id' => 0])));
        }
        $this->entry(['title' => 'Bins', 'start_date' => '2026-12-29', 'end_date' => '2026-12-29', 'repeats' => 'month_day']);
        // Its last time, of three days, ends on the first day shown.
        $this->entry(['title' => 'Camp', 'start_date' => '2026-12-04', 'end_date' => '2026-12-06', 'repeats' => 'two_weeks', 'repeats_until' => '2026-12-19']);

        $this->assertSame(['Camp' => ['2026-12-18'], 'Bins' => ['2026-12-29']], $this->shown());
    }

    public function test_a_day_is_found_however_many_before_it_are_left_out(): void
    {
        foreach (['week' => '2026-01-07', 'two_weeks' => '2026-01-07', 'month_day' => '2026-01-31', 'month_weekday' => '2026-01-29', 'year' => '2024-02-29'] as $repeats => $first) {
            $entry = $this->entry(['repeats' => $repeats, 'start_date' => $first, 'end_date' => $first]);
            $days = array_slice($entry->daysWithin(Carbon::parse($first), Carbon::parse($first)->addYears(31)), 0, 30);
            foreach ([1, 7, 29] as $skipped) {
                $entry->skipped_days = array_slice($days, 0, $skipped);
                $this->assertSame([$days[$skipped], $days[$skipped]], [$entry->firstDay(), $entry->nearestDay(Carbon::parse($first))], "$repeats, $skipped left out");
            }
            // Over, with its last days left out.
            $entry->repeats_until = Carbon::parse($days[29]);
            $entry->skipped_days = array_slice($days, 10);
            $this->assertSame($days[9], $entry->nearestDay(Carbon::parse($days[29])->addDay()), $repeats);
        }
    }

    public function test_only_who_may_write_skips_a_day(): void
    {
        $entry = $this->entry(['repeats' => 'week']);
        $this->actingAs(Member::factory()->create())->post($this->url($entry, 'skip'), ['day' => '2026-12-26'])->assertNotFound();
        $elsewhere = GroupCalendarEntry::factory()->create(['repeats' => 'week']);
        $this->actingAs($this->member)->post($this->url($elsewhere, 'skip'), ['day' => '2026-12-26'])->assertRedirect();
        $this->assertSame(0, GroupCalendarEntry::query()->whereNotNull('skipped_days')->count());
    }

    public function test_what_repeats_is_among_what_comes_next(): void
    {
        $this->entry(['title' => 'bins', 'start_date' => '2026-01-06', 'end_date' => '2026-01-06', 'repeats' => 'week']);
        $this->entry(['title' => 'once', 'start_date' => '2026-12-30', 'end_date' => '2026-12-30']);
        $this->entry(['title' => 'camp', 'start_date' => '2025-12-25', 'end_date' => '2025-12-28', 'repeats' => 'year']);

        $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('upcoming.entries', fn ($entries) => $entries->mapWithKeys(fn ($entry) => [$entry['title'] => $entry['days']])->sortKeys()->all()
                === ['bins' => ['2026-12-29', '2027-01-05'], 'camp' => ['2026-12-25'], 'once' => ['2026-12-30']]));
    }

    public function test_the_group_page_is_handed_what_happens_once_whatever_repeats_before_it(): void
    {
        foreach (['2026-12-28', '2026-12-29', '2026-12-30'] as $day) {
            $this->entry(['title' => $day, 'start_date' => $day, 'end_date' => $day, 'repeats' => 'week']);
        }
        foreach (['2027-01-04', '2027-01-05', '2027-01-07'] as $day) {
            $this->entry(['title' => "once {$day}", 'start_date' => $day, 'end_date' => $day]);
        }
        $this->entry(['title' => 'birthday', 'start_date' => '2020-01-06', 'end_date' => '2020-01-06', 'repeats' => 'year']);

        $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('upcoming.entries', fn ($entries) => $entries->mapWithKeys(fn ($entry) => [$entry['title'] => $entry['days']])->sortKeys()->all() === [
                '2026-12-28' => ['2026-12-28'], '2026-12-29' => ['2026-12-29'], '2026-12-30' => ['2026-12-30'],
                'birthday' => ['2027-01-06'], 'once 2027-01-04' => ['2027-01-04'], 'once 2027-01-05' => ['2027-01-05'],
            ]));
    }

    private function addFromMessage(GroupMessage $message, string $title = 'Dentist'): TestResponse
    {
        return $this->actingAs($this->member)->postJson("/groups/{$this->group->getKey()}/talk/messages/{$message->getKey()}/calendar", ['title' => $title, 'start' => '2026-12-30', 'end' => '2026-12-30', 'time' => '18:00']);
    }

    private function message(?Member $author = null): GroupMessage
    {
        return app(CreateGroupMessage::class)($author ?? $this->member, $this->group, 'Dentist at 18:00 on 12/30.');
    }

    public function test_a_talk_message_is_put_in_the_calendar_once_and_says_so_to_open_screens(): void
    {
        $message = $this->message($this->join($this->group));

        $answer = $this->addFromMessage($message)->assertOk()->assertJsonPath('message.calendarEntry', ['title' => 'Dentist', 'day' => '2026-12-30']);
        $this->assertGreaterThan(0, $answer->json('version'));
        $this->addFromMessage($message, 'Again')->assertOk()->assertJsonPath('message.calendarEntry.title', 'Dentist');
        $this->assertDatabaseCount('group_calendar_entries', 1);

        $this->getJson("/groups/{$this->group->getKey()}/talk/messages?reactionsAfter=0")->assertJsonPath('touched.0.calendarEntry.title', 'Dentist');
        app(DeleteGroupMessage::class)($message->author, $message);
        $this->assertNull(GroupCalendarEntry::sole()->group_message_id);
        $this->addFromMessage($message)->assertJsonValidationErrors(['title' => 'Someone has deleted this message.']);
    }

    public function test_a_talk_message_out_of_reach_is_not_put_in_the_calendar(): void
    {
        $message = $this->message();
        $elsewhere = Group::factory()->create();
        $this->join($elsewhere, $this->member);
        $this->actingAs($this->member)->postJson("/groups/{$elsewhere->getKey()}/talk/messages/{$message->getKey()}/calendar", ['title' => 'x', 'start' => '2026-12-30', 'end' => '2026-12-30'])->assertJsonValidationErrors('title');
        $this->actingAs(Member::factory()->create())->postJson("/groups/{$this->group->getKey()}/talk/messages/{$message->getKey()}/calendar", ['title' => 'x', 'start' => '2026-12-30', 'end' => '2026-12-30'])->assertNotFound();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->addFromMessage($message)->assertNotFound();
        $this->assertDatabaseCount('group_calendar_entries', 0);
    }
}
