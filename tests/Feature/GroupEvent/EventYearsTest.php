<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\EventYears;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventSeries;
use App\Models\Member;

/** An occasion held every year, put together from the events of each. */
class EventYearsTest extends GroupEventTestCase
{
    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->modern();
        $this->member = $this->joined();
    }

    private function held(string $day, string $name = '花見', array $more = []): GroupEvent
    {
        return $this->event(['name' => $name, 'open_date' => $day, 'member_id' => $this->member->getKey(), ...$more]);
    }

    public function test_offers_events_near_the_same_day_of_other_years_and_knows_those_named_alike(): void
    {
        $event = $this->held('2026-03-28', '第8回 川べりの花見 2026');
        $alike = $this->held('2025-04-05', '第７回　川べりの花見 2025');
        $near = $this->held('2024-03-16', '清掃');
        $this->held('2025-10-05', '第6回 川べりの花見'); // another season
        $this->held('2026-04-04', '川べりの花見'); // the same year
        $this->event(['group_id' => Group::factory()->create()->getKey(), 'open_date' => '2025-04-05', 'name' => '川べりの花見']);

        $this->assertSame([[$alike->getKey(), true], [$near->getKey(), false]], array_map(fn (array $one): array => [$one['id'], $one['alike']], EventYears::candidates($event)));
    }

    public function test_the_turn_of_the_year_is_near(): void
    {
        $this->assertCount(1, EventYears::candidates(tap($this->held('2026-01-02', '初詣'), fn () => $this->held('2024-12-31', '初詣'))));
    }

    public function test_putting_together_joins_two_series_into_one_and_leaves_the_events_as_they_were(): void
    {
        [$a, $b, $c, $d] = array_map(fn (int $year): GroupEvent => $this->held("{$year}-04-01"), [2021, 2022, 2023, 2024]);
        EventYears::link($a, [$b->getKey()]);
        EventYears::link($c, [$d->getKey()]);
        $written = $a->refresh()->updated_at;
        $this->travel(1)->hours();

        $this->actingAs($this->member)->post(route('group.events.years.store', $a), ['events' => [$c->getKey()]])->assertRedirect(route('group.events.years.show', $a));

        $this->assertSame(1, GroupEventSeries::count());
        $this->assertSame(4, EventYears::beside($a->refresh()));
        $this->assertEquals($written, $a->updated_at);
        $this->assertSame([], EventYears::candidates($a));
    }

    public function test_an_event_of_another_group_is_never_put_in(): void
    {
        $event = $this->held('2025-04-01');
        $elsewhere = $this->event(['group_id' => Group::factory()->create()->getKey(), 'open_date' => '2024-04-01']);
        $this->actingAs($this->member)->post(route('group.events.years.store', $event), ['events' => [$elsewhere->getKey()]])->assertRedirect();
        $this->assertSame([null, null], [$event->refresh()->group_event_series_id, $elsewhere->refresh()->group_event_series_id]);
    }

    public function test_the_years_tell_what_came_before_the_day_and_after_it(): void
    {
        $last = $this->held('2025-04-05', more: ['created_at' => '2025-02-15 09:00:00']);
        $event = $this->held('2026-03-28');
        EventYears::link($event, [$last->getKey()]);
        $this->comment($last, $this->member, ['body' => 'mats', 'created_at' => '2025-04-01 09:00:00']);
        $this->comment($last, $this->joined(), ['body' => 'lovely', 'created_at' => '2025-04-05 20:00:00']);

        $years = $this->props($this->member, route('group.events.years.show', $event), 'group/event/years')['years'];
        $this->assertSame([$last->getKey(), $event->getKey()], array_column($years, 'id'));
        $this->assertSame(['2025-02-15', ['mats'], [true], ['lovely'], [false]], [
            $years[0]['announced'], array_column($years[0]['before'], 'body'), array_column($years[0]['before'], 'byOrganizer'),
            array_column($years[0]['after'], 'body'), array_column($years[0]['after'], 'byOrganizer'),
        ]);
    }

    public function test_only_who_may_post_an_event_puts_together_or_takes_out_and_only_readers_see(): void
    {
        [$a, $b] = [$this->held('2025-04-01'), $this->held('2024-04-01')];
        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly, 'topic_read_access' => TopicReadAccess::MembersOnly]);
        EventYears::link($a, [$b->getKey()]);

        $this->actingAs($this->member)->get(route('group.events.years.show', $a))->assertOk();
        $this->post(route('group.events.years.store', $a), ['events' => [$b->getKey()]])->assertNotFound();
        $this->post(route('group.events.years.delete', $a))->assertNotFound();
        $this->actingAs(Member::factory()->create())->get(route('group.events.years.show', $a))->assertNotFound();
    }

    public function test_the_last_one_left_is_in_no_series(): void
    {
        [$a, $b] = [$this->held('2025-04-01'), $this->held('2024-04-01')];
        EventYears::link($a, [$b->getKey()]);
        $this->actingAs($this->member)->post(route('group.events.years.delete', $a->refresh()))->assertRedirect(route('group.events.show', $a));
        $this->assertNull($b->refresh()->group_event_series_id);
        $this->get(route('group.events.years.show', $b))->assertRedirect(route('group.events.show', $b));
    }

    public function test_an_event_made_from_last_years_joins_it_when_asked(): void
    {
        $last = $this->held('2025-10-12');
        $this->assertTrue($this->props($this->member, route('group.events.new', [$this->group, 'copy_of' => $last->getKey()]), 'group/event/edit')['copyOf']['heldYearly']);
        $store = fn (array $more) => $this->actingAs($this->member)->post(route('group.events.store', $this->group), $this->form(['copy_of' => $last->getKey(), ...$more]))->assertSessionHasNoErrors();

        $store([]);
        $this->assertNull($last->refresh()->group_event_series_id);
        $store(['same_occasion' => true]);
        $this->assertSame(2, EventYears::beside($last->refresh()));
    }
}
