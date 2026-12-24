<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Features\GroupEvent\Queries\JoinedEventsAhead;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Feature;
use App\Support\ModernHome;
use App\Support\SnsSettingKey;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** docs/internals/home-issues.md, "The reader's events". */
class HomeJoinedEventsTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-28 21:30:00');
        config(['openpne.surface_mode' => 'modern_only']);

        $this->viewer = Member::factory()->create();
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->viewer->getKey()]);
    }

    public function test_the_front_page_lists_what_the_reader_joined_soonest_first_through_the_day(): void
    {
        $later = $this->joined(['open_date' => '2026-12-01']);
        $evening = $this->joined(['open_date' => '2026-08-28', 'open_time' => '19:00']);
        $allDay = $this->joined(['open_date' => '2026-08-28']);
        $this->joined(['open_date' => '2026-08-27']);
        GroupEvent::factory()->create(['group_id' => $this->group->getKey()]);

        $this->assertSame([$allDay->getKey(), $evening->getKey(), $later->getKey()], $this->listed('/'));

        $this->actingAs($this->viewer)->get('/')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('home/issue')
            ->where('joinedEvents.1.openDate', '2026-08-28')
            ->where('joinedEvents.1.openTime', '19:00')
            ->where('joinedEvents.1.participantCount', 1)
            ->where('joinedEvents.1.group.name', $this->group->name));

        $evening->participants()->detach($this->viewer);
        $this->assertSame([$allDay->getKey(), $later->getKey()], $this->listed('/'));
    }

    public function test_it_is_the_readers_own_list(): void
    {
        $this->joined([]);
        $other = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $other->getKey()]);

        $this->actingAs($other)->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('joinedEvents', []));
    }

    public function test_an_event_the_reader_may_no_longer_read_is_left_out(): void
    {
        $event = $this->joined([]);
        GroupMember::query()->where('member_id', $this->viewer->getKey())->delete();

        $this->assertSame([], $this->listed('/'));

        $this->group->update(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->assertSame([$event->getKey()], $this->listed('/'));
    }

    public function test_only_the_page_that_is_home_lists_them(): void
    {
        $event = $this->joined([]);
        $this->assertSame([], $this->listed('/dashboard'));

        $this->setSnsSetting(SnsSettingKey::ModernHome, ModernHome::WhatsNew);
        $this->assertSame([$event->getKey()], $this->listed('/'));
        $this->assertSame([], $this->listed('/home/latest'));
    }

    public function test_none_while_events_are_switched_off(): void
    {
        $this->joined([]);
        $this->setSnsSetting(Feature::GroupEvent->settingKey(), false);

        $this->assertSame([], $this->listed('/'));
    }

    private function joined(array $attributes): GroupEvent
    {
        $event = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), ...$attributes]);
        $event->participants()->attach($this->viewer);

        return $event;
    }

    public function test_a_day_whose_midnight_a_clock_change_skips_keeps_its_events(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('America/Santiago');

        try {
            Carbon::setTestNow('2026-09-06 12:00:00');
            $event = $this->joined([]);
            DB::table('group_events')->where('id', $event->getKey())->update(['open_date' => '2026-09-06 00:00:00']);

            $this->assertSame([$event->getKey()], app(JoinedEventsAhead::class)($this->viewer, CarbonImmutable::now())->modelKeys());
        } finally {
            date_default_timezone_set($zone);
        }
    }

    /** @return list<int> */
    private function listed(string $url): array
    {
        return array_column($this->actingAs($this->viewer)->get($url)->assertOk()->inertiaProps('joinedEvents'), 'id');
    }
}
