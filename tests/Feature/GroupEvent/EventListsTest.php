<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\GroupEventCommentThread;
use App\Features\GroupEvent\Queries\EventParticipants;
use App\Features\GroupEvent\Queries\ListGroupEvents;
use App\Features\GroupEvent\Queries\ListJoinedGroupEvents;
use App\Features\GroupEvent\Queries\RecentGroupEvents;
use App\Features\GroupEvent\Queries\RecentJoinedGroupEvents;
use App\Features\GroupEvent\Queries\RecentPublicGroupEvents;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupEvent;
use Illuminate\Support\Facades\DB;

/** What each list holds and in which order, and how a thread is cut into pages. */
class EventListsTest extends GroupEventTestCase
{
    /** Rows alone, as many as a list needs to be cut: $count events, E1 the oldest, one a minute. */
    private function rows(int $count): void
    {
        DB::table('group_events')->insert(array_map(fn (int $i): array => [
            'group_id' => $this->group->getKey(), 'name' => "E{$i}", 'body' => 'x', 'open_date' => '2026-10-17', 'open_date_comment' => '', 'area' => 'x',
            'bumped_at' => now()->subMinutes(100 - $i)->utc()->toDateTimeString(), 'created_at' => now()->utc(), 'updated_at' => now()->utc(),
        ], range(1, $count)));
    }

    public function test_each_list_is_newest_activity_first_and_counts_the_comments(): void
    {
        $reader = $this->joined();
        $this->rows(6);
        // The oldest is lifted by a comment above the younger ones.
        $lifted = GroupEvent::where('name', 'E1')->sole();
        $lifted->forceFill(['bumped_at' => now()])->save();
        $this->comment($lifted, $reader);
        $this->comment($lifted, $reader);

        $lists = [
            'board' => [app(ListGroupEvents::class)($this->group), ['E1', 'E6', 'E5', 'E4', 'E3', 'E2']],
            'the group page' => [app(RecentGroupEvents::class)($this->group), array_slice(['E1', 'E6', 'E5', 'E4', 'E3', 'E2'], 0, RecentGroupEvents::LIMIT)],
            'of the joined groups' => [(new ListJoinedGroupEvents)($reader), ['E1', 'E6', 'E5', 'E4', 'E3', 'E2']],
            'recent of the joined groups' => [(new RecentJoinedGroupEvents)($reader, 3), ['E1', 'E6', 'E5']],
            'recent of the public groups' => [(new RecentPublicGroupEvents)(3), ['E1', 'E6', 'E5']],
        ];
        foreach ($lists as $name => [$events, $expected]) {
            $this->assertSame($expected, $events->pluck('name')->all(), $name);
            $this->assertSame([2, 0], $events->take(2)->map(fn ($event) => (int) $event->comments_count)->all(), $name);
        }
        $this->assertTrue($lists['of the joined groups'][0]->first()->relationLoaded('group'));
        $this->assertSame('Hikers', $lists['of the joined groups'][0]->first()->group->name);
    }

    public function test_the_group_page_and_the_joined_list_are_cut(): void
    {
        $this->rows(51);
        // By activity and not by age: the oldest leads, and the cut falls elsewhere.
        GroupEvent::where('name', 'E1')->update(['bumped_at' => now()->utc()]);

        $this->assertCount(RecentGroupEvents::LIMIT, app(RecentGroupEvents::class)($this->group));
        $page = (new ListJoinedGroupEvents)($this->joined());
        $this->assertSame([51, 50, 'E1', 'E3'], [$page->total(), $page->count(), $page->first()->name, $page->last()->name]);
    }

    public function test_joined_lists_go_by_membership_and_the_public_one_by_who_may_read(): void
    {
        $reader = $this->joined();
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $mine = $this->event();
        $public = $this->event(['group_id' => Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone])->getKey()]);

        $this->assertSame([$mine->getKey()], (new ListJoinedGroupEvents)($reader)->getCollection()->modelKeys());
        $this->assertSame([$mine->getKey()], (new RecentJoinedGroupEvents)($reader)->modelKeys());
        $this->assertSame([$public->getKey()], (new RecentPublicGroupEvents)()->modelKeys());
    }

    public function test_the_roster_lists_who_joined(): void
    {
        $event = $this->event();
        $event->participants()->attach([$this->joined()->getKey(), $this->joined()->getKey()]);
        $this->joined();

        $this->assertEqualsCanonicalizing($event->participants()->allRelatedIds()->all(), app(EventParticipants::class)($event)->pluck('id')->all());
        $this->assertSame(2, $event->participantCount());
    }

    /** @param  list<int>  $numbers */
    private function thread(array $numbers): GroupEvent
    {
        $event = $this->event();
        DB::table('group_event_comments')->insert(array_map(fn (int $number): array => [
            'group_event_id' => $event->getKey(), 'number' => $number, 'body' => 'x', 'created_at' => now()->utc(), 'updated_at' => now()->utc(),
        ], $numbers));

        return $event;
    }

    public function test_a_thread_opens_on_its_newest_page_and_can_be_walked_from_the_first(): void
    {
        $event = $this->thread(range(1, 25));

        $newest = GroupEventCommentThread::paginate($event);
        $this->assertSame(range(6, 25), $newest->comments->pluck('number')->all());
        $this->assertSame([25, 2, 6, 25], [$newest->total, $newest->lastPage, $newest->firstNumber(), $newest->lastNumber()]);
        $this->assertTrue($newest->hasPages());
        $this->assertTrue($newest->hasOlder());
        $this->assertFalse($newest->hasNewer());
        $this->assertSame(2, $newest->olderPage());

        $first = GroupEventCommentThread::paginate($event, order: 'asc');
        $this->assertSame(range(1, 20), $first->comments->pluck('number')->all());
        $this->assertFalse($first->hasOlder());
        $this->assertTrue($first->hasNewer());
        $this->assertSame(2, $first->newerPage());
    }

    public function test_a_thread_goes_by_the_order_written_and_not_by_the_numbers(): void
    {
        // Numbers of an OpenPNE 3 site can be out of order.
        $event = $this->thread([99, 1, 50]);

        foreach (['asc', null] as $order) {
            $thread = GroupEventCommentThread::paginate($event, order: $order);
            $this->assertSame([99, 1, 50], $thread->comments->pluck('number')->all());
            $this->assertFalse($thread->hasPages());
            $this->assertSame(3, $thread->total);
        }
    }
}
