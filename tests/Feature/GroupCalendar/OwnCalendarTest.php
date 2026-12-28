<?php

declare(strict_types=1);

namespace Tests\Feature\GroupCalendar;

use App\Features\GroupCalendar\Queries\CalendarItems;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** An entry that is a member's own and no group's (docs/internals/group-calendar.md, "A member's own"). */
class OwnCalendarTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $member;

    private Member $other;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->travelTo('2026-12-26 10:00:00');
        $this->group = Group::factory()->create();
        [$this->member, $this->other] = Member::factory()->count(2)->create()->all();
        foreach ([$this->member, $this->other] as $member) {
            GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);
        }
    }

    private function own(array $with = []): GroupCalendarEntry
    {
        return GroupCalendarEntry::factory()->create($with + [
            'group_id' => null, 'owner_id' => $this->member->getKey(), 'member_id' => $this->member->getKey(), 'title' => 'Dentist', 'start_date' => '2027-01-07', 'end_date' => '2027-01-07',
        ]);
    }

    /** @return list<string> */
    private function titles(Member $as, string $url): array
    {
        $titles = [];
        $this->actingAs($as)->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$titles): void {
            $titles = array_column($page->toArray()['props']['entries'], 'title');
        });

        return $titles;
    }

    public function test_an_own_entry_stands_beside_the_groups_for_its_member_and_for_nobody_else(): void
    {
        $this->actingAs($this->member)->from('/calendar')
            ->post('/calendar', ['title' => 'Dentist', 'start' => '2027-01-07', 'end' => '2027-01-07', 'time' => '10:00'])
            ->assertRedirect('/calendar')->assertSessionHasNoErrors();
        GroupCalendarEntry::factory()->create(['group_id' => $this->group->getKey(), 'title' => 'Practice', 'start_date' => '2027-01-08', 'end_date' => '2027-01-08']);

        $this->assertSame(['Dentist', 'Practice'], $this->titles($this->member, '/calendar'));
        $this->assertSame(['Practice'], $this->titles($this->other, '/calendar'));
        // Not on the group's own page either, which its member would take for what the others see.
        $this->assertSame(['Practice'], $this->titles($this->member, "/groups/{$this->group->getKey()}/calendar"));
    }

    public function test_a_member_of_no_group_keeps_a_calendar(): void
    {
        $alone = Member::factory()->create();
        $this->own(['owner_id' => $alone->getKey(), 'member_id' => $alone->getKey(), 'repeats' => 'week']);

        $this->assertSame(['Dentist'], $this->titles($alone, '/calendar'));
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function changes(): iterable
    {
        $form = ['title' => 'Mine now', 'start' => '2027-01-14', 'end' => '2027-01-14'];
        yield 'edit' => ['edit', $form];
        yield 'change a day' => ['change-day', $form + ['day' => '2027-01-14']];
        yield 'skip' => ['skip', ['day' => '2027-01-14']];
        yield 'delete' => ['delete', []];
    }

    /** @param  array<string, string>  $sent */
    #[DataProvider('changes')]
    public function test_another_member_changes_nothing_by_either_address(string $what, array $sent): void
    {
        $entry = $this->own(['repeats' => 'week']);
        $before = $entry->fresh()->getAttributes();

        $this->actingAs($this->other)->post("/calendar/{$entry->getKey()}/{$what}", $sent);
        $this->actingAs($this->other)->post("/groups/{$this->group->getKey()}/calendar/{$entry->getKey()}/{$what}", $sent);

        $this->assertSame($before, $entry->fresh()?->getAttributes());
        $this->assertDatabaseCount('group_calendar_entries', 1);
    }

    /** @param  array<string, string>  $sent */
    #[DataProvider('changes')]
    public function test_a_groups_entry_is_not_changed_by_the_address_of_an_own_one(string $what, array $sent): void
    {
        $entry = GroupCalendarEntry::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->member->getKey(), 'start_date' => '2027-01-07', 'end_date' => '2027-01-07', 'repeats' => 'week']);
        $before = $entry->fresh()->getAttributes();

        $this->actingAs($this->member)->post("/calendar/{$entry->getKey()}/{$what}", $sent);

        $this->assertSame($before, $entry->fresh()?->getAttributes());
    }

    public function test_its_member_changes_a_day_and_the_new_entry_is_theirs_too(): void
    {
        $entry = $this->own(['repeats' => 'week']);

        $this->actingAs($this->member)->post("/calendar/{$entry->getKey()}/change-day", ['day' => '2027-01-14', 'title' => 'Dentist, later', 'start' => '2027-01-15', 'end' => '2027-01-15'])->assertSessionHasNoErrors();
        $this->actingAs($this->member)->post("/calendar/{$entry->getKey()}/skip", ['day' => '2027-01-21'])->assertSessionHasNoErrors();

        $this->assertSame(['2027-01-14', '2027-01-21'], $entry->fresh()->skipped_days);
        $moved = GroupCalendarEntry::query()->where('title', 'Dentist, later')->sole();
        $this->assertNull($moved->group_id);
        $this->assertSame((int) $this->member->getKey(), (int) $moved->owner_id);

        $this->actingAs($this->member)->post("/calendar/{$entry->getKey()}/delete");
        $this->assertModelMissing($entry);
    }

    public function test_a_day_changed_twice_does_not_speak_of_anybody_else(): void
    {
        $entry = $this->own(['repeats' => 'week']);
        $sent = ['day' => '2027-01-14', 'title' => 'Dentist, later', 'start' => '2027-01-15', 'end' => '2027-01-15'];

        $this->actingAs($this->member)->post("/calendar/{$entry->getKey()}/change-day", $sent)->assertSessionHasNoErrors();
        $this->actingAs($this->member)->post("/calendar/{$entry->getKey()}/change-day", $sent)
            ->assertSessionHasErrors(['title' => 'This day is no longer among the repeats.']);
    }

    public function test_where_the_page_holds_too_many_repeats_the_latest_are_left_out_and_not_the_own_ones(): void
    {
        $this->own(['repeats' => 'week']);
        $row = GroupCalendarEntry::factory()->make(['group_id' => $this->group->getKey(), 'member_id' => $this->member->getKey(), 'title' => 'Practice', 'start_date' => '2027-01-08', 'end_date' => '2027-01-08', 'repeats' => 'week'])->getAttributes();
        // In parts: SQLite before 3.32 takes 999 values at once.
        foreach (array_chunk(array_fill(0, CalendarItems::MOST, $row), 100) as $rows) {
            GroupCalendarEntry::query()->insert($rows);
        }

        $this->assertContains('Dentist', $this->titles($this->member, '/calendar'));
    }

    public function test_the_search_finds_it_for_its_member_alone(): void
    {
        $this->own(['note' => 'bring the card']);

        $this->actingAs($this->member)->get('/search/calendar?keyword=card')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 1)->where('entries.data.0.group', null));
        $this->actingAs($this->other)->get('/search/calendar?keyword=card')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('entries.data', 0));
    }

    public function test_it_goes_with_its_member(): void
    {
        // The first member cannot withdraw.
        $entry = $this->own(['owner_id' => $this->other->getKey(), 'member_id' => $this->other->getKey()]);
        app(WithdrawMember::class)($this->other);

        $this->assertModelMissing($entry);
    }
}
