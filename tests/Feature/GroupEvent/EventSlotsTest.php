<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\AiProposals\ProposedPost;
use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Actions\SetWaiting;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\Member\Actions\WithdrawMember;
use App\Mcp\PostKind;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventSlot;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** docs/internals/group-boards.md, "Slots of an event". */
class EventSlotsTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $organizer;

    private GroupEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        config(['openpne.surface_mode' => 'modern_default']);
        $this->group = Group::factory()->create(['name' => 'Book club']);
        Member::factory()->create();
        $this->organizer = $this->member('Olga');
        $this->event = GroupEvent::factory()->create([
            'group_id' => $this->group->getKey(), 'member_id' => $this->organizer->getKey(), 'name' => 'Bazaar', 'body' => 'Help wanted',
            'open_date' => now()->addDays(10), 'application_deadline' => null, 'area' => 'Hall', 'capacity' => null,
        ]);
        $this->save([['name' => 'Desk', 'capacity' => 1], ['name' => 'Kitchen', 'capacity' => 2]])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function member(string $name): Member
    {
        $member = Member::factory()->create(['name' => $name, 'locale' => 'en']);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    /** @param  list<array<string, mixed>>|null  $slots */
    private function save(?array $slots, array $changes = []): TestResponse
    {
        return $this->actingAs($this->organizer)->post(route('group.events.update', $this->event), [
            'name' => 'Bazaar', 'body' => 'Help wanted', 'area' => 'Hall', 'open_date' => now()->addDays(10)->format('Y-m-d'), 'slots' => $slots, ...$changes,
        ]);
    }

    private function slot(string $name): GroupEventSlot
    {
        return GroupEventSlot::query()->where('group_event_id', $this->event->getKey())->where('name', $name)->firstOrFail();
    }

    private function join(Member $member, string $slot): TestResponse
    {
        return $this->actingAs($member)->post(route('group.events.participation.store', $this->event), ['slot_id' => $this->slot($slot)->getKey()]);
    }

    private function wait(Member $member, string $slot): TestResponse
    {
        return $this->actingAs($member)->post(route('group.events.waiting.store', $this->event), ['slot_id' => $this->slot($slot)->getKey()]);
    }

    /** @return array<string, list<string>> slot => who is in it */
    private function roster(): array
    {
        $roster = [];
        foreach ($this->event->participants()->orderBy('group_event_members.id')->get() as $member) {
            $roster[GroupEventSlot::find($member->pivot->group_event_slot_id)->name ?? ''][] = $member->name;
        }

        return $roster;
    }

    public function test_each_slot_takes_its_own_number_and_a_member_one_of_them(): void
    {
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];

        $this->join($aki, 'Desk')->assertSessionHas('status', 'You joined the event.');
        $this->join($ben, 'Desk')->assertSessionHas('error', 'This slot is full.');
        $this->join($ben, 'Kitchen')->assertSessionHas('status', 'You joined the event.');

        $this->assertSame(['Desk' => ['Aki'], 'Kitchen' => ['Ben']], $this->roster());
    }

    public function test_a_slot_has_to_be_chosen_and_be_of_this_event(): void
    {
        $aki = $this->member('Aki');
        $other = GroupEventSlot::query()->create(['group_event_id' => GroupEvent::factory()->create(['group_id' => $this->group->getKey()])->getKey(), 'name' => 'Else', 'position' => 0]);

        foreach ([[], ['slot_id' => $other->getKey()]] as $sent) {
            $this->actingAs($aki)->post(route('group.events.participation.store', $this->event), $sent)->assertSessionHas('error', 'Choose a slot of this event.');
        }
        $this->actingAs($aki)->post(route('group.events.comment.store', $this->event), ['body' => 'I come', 'participate' => '1'])->assertSessionHas('error', 'Choose a slot of this event.');

        $this->assertSame([], $this->roster());
        $this->assertSame(0, $this->event->comments()->count());
    }

    public function test_a_change_of_slot_gives_the_place_left_to_who_waits_for_it_and_a_full_one_keeps_the_member(): void
    {
        [$aki, $ben, $cho] = [$this->member('Aki'), $this->member('Ben'), $this->member('Cho')];
        $this->join($aki, 'Desk');
        $this->wait($ben, 'Desk')->assertSessionHas('status', 'You joined the waiting list.');

        $this->join($aki, 'Kitchen')->assertSessionHas('status');
        $this->assertSame(['Kitchen' => ['Aki'], 'Desk' => ['Ben']], $this->roster());

        $this->join($cho, 'Kitchen');
        $this->join($ben, 'Kitchen')->assertSessionHas('error', 'This slot is full.');
        $this->assertSame(['Kitchen' => ['Aki', 'Cho'], 'Desk' => ['Ben']], $this->roster());
    }

    public function test_the_turn_is_counted_in_the_slot_and_the_notice_names_it(): void
    {
        [$aki, $ben, $cho, $dan, $eve] = array_map($this->member(...), ['Aki', 'Ben', 'Cho', 'Dan', 'Eve']);
        $this->join($aki, 'Desk');
        $this->join($ben, 'Kitchen');
        $this->join($cho, 'Kitchen');
        $this->wait($dan, 'Desk');
        $this->wait($eve, 'Kitchen');
        $this->assertSame(1, EventWaitingList::positionOf($this->event->fresh(), $eve));

        app(WithdrawMember::class)($ben);

        $this->assertSame(['Desk' => ['Aki'], 'Kitchen' => ['Cho', 'Eve']], $this->roster());
        $this->assertSame(1, EventWaitingList::positionOf($this->event->fresh(), $dan));
        $row = $this->withoutVite()->actingAs($eve)->get('/notifications')->viewData('page')['props']['feed']['data'][0];
        $this->assertStringContainsString('Kitchen', $row['excerpt']);
    }

    public function test_waiting_for_another_slot_goes_to_the_end_of_its_list(): void
    {
        $this->save([['id' => $this->slot('Desk')->getKey(), 'name' => 'Desk', 'capacity' => 0], ['id' => $this->slot('Kitchen')->getKey(), 'name' => 'Kitchen', 'capacity' => 0]]);
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];
        $this->wait($aki, 'Desk');
        $this->wait($ben, 'Kitchen');
        $this->wait($aki, 'Kitchen');

        $event = $this->event->fresh();
        $this->assertSame([1, 2], [EventWaitingList::positionOf($event, $ben), EventWaitingList::positionOf($event, $aki)]);
        $this->assertSame([0, 2], array_column(EventSlots::overview($event), 'waitingCount'));
    }

    public function test_an_edit_keeps_the_slots_it_names_and_refuses_to_take_away_one_in_use(): void
    {
        $this->join($this->member('Aki'), 'Desk');
        $desk = $this->slot('Desk')->getKey();

        $this->save([['name' => 'Kitchen', 'capacity' => 2]])->assertSessionHasErrors(['slots' => 'Somebody takes part in “Desk”, so it cannot be removed.']);
        $this->save(null)->assertSessionHasErrors('slots');
        $this->save([['name' => 'Garden', 'capacity' => null], ['id' => $desk, 'name' => 'Front desk', 'capacity' => 3]])->assertSessionHasNoErrors();

        $this->assertSame([['Garden', null], ['Front desk', 3]], $this->event->fresh()->slots->map(fn (GroupEventSlot $slot): array => [$slot->name, $slot->capacity])->all());
        $this->assertSame(['Front desk' => ['Aki']], $this->roster());
    }

    public function test_a_form_without_the_field_keeps_the_slots_and_the_event_gets_no_capacity(): void
    {
        $this->actingAs($this->organizer)->post(route('group.events.update', $this->event), [
            'name' => 'Bazaar', 'body' => 'New text', 'area' => 'Hall', 'open_date' => now()->addDays(10)->format('Y-m-d'), 'capacity' => 5,
        ])->assertSessionHasNoErrors();

        $event = $this->event->fresh();
        $this->assertSame('New text', $event->body);
        $this->assertCount(2, $event->slots);
        $this->assertNull($event->capacity);
    }

    public function test_who_joined_before_there_were_slots_stays_and_chooses_one(): void
    {
        $this->save(null, ['capacity' => 1]);
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];
        app(SetParticipation::class)($aki, $this->event->fresh(), true);
        app(SetWaiting::class)($ben, $this->event->fresh(), true);

        $this->save([['name' => 'Desk', 'capacity' => 1]])->assertSessionHasNoErrors();
        $this->assertSame(['' => ['Aki']], $this->roster());

        $this->join($aki, 'Desk')->assertSessionHas('status');
        $this->assertSame(['Desk' => ['Aki']], $this->roster());
    }

    public function test_a_new_event_and_a_copy_have_slots(): void
    {
        $this->actingAs($this->organizer)->post(route('group.events.store', $this->group), [
            'name' => 'Fair', 'body' => 'x', 'area' => 'Park', 'open_date' => now()->addDays(3)->format('Y-m-d'), 'capacity' => 9, 'slots' => [['name' => '10:00', 'capacity' => 4]],
        ])->assertSessionHasNoErrors();
        $event = GroupEvent::query()->where('name', 'Fair')->firstOrFail();
        $this->assertSame([null, ['10:00']], [$event->capacity, $event->slots->pluck('name')->all()]);

        $copy = $this->withoutVite()->get(route('group.events.new', ['group' => $this->group, 'copy_of' => $event->getKey()]))->viewData('page')['props']['copyOf'];
        $this->assertSame([['id' => null, 'name' => '10:00', 'capacity' => 4]], $copy['slots']);
    }

    public function test_classic_offers_each_slot_and_lists_who_is_in_it(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];
        $this->join($aki, 'Desk');

        $this->actingAs($ben)->get(route('group.events.show', $this->event))->assertOk()->assertSeeInOrder(['Desk', '1 / 1', 'Join the waiting list', 'Kitchen', '0 / 2', 'Participate in this slot'])->assertDontSee('name="participate"', false);
        $this->wait($ben, 'Desk');
        $this->get(route('group.events.member_list', $this->event))->assertOk()->assertSeeInOrder(['Desk', 'Aki', 'Waiting list: Desk', 'Ben']);
        $this->actingAs($this->organizer)->get(route('group.events.edit', $this->event))->assertOk()->assertDontSee('name="capacity"', false);
    }

    public function test_a_press_to_wait_from_another_slot_moves_or_keeps_the_place(): void
    {
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];
        $this->join($ben, 'Desk');
        $this->join($aki, 'Kitchen');

        $this->wait($aki, 'Desk')->assertSessionHas('error', 'This slot is full.');
        $this->wait($ben, 'Kitchen')->assertSessionHas('status', 'You are taking part in this event.');

        $this->assertSame(['Desk' => [], 'Kitchen' => ['Ben', 'Aki']], [...['Desk' => []], ...$this->roster()]);
    }

    public function test_the_pages_ask_no_more_for_more_slots(): void
    {
        $count = function (string $route): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->withoutVite()->actingAs($this->organizer)->get(route($route, $this->event))->assertOk();

            return count(DB::getQueryLog());
        };
        // The first visit after a save warms what later ones find in the cache.
        $count('group.events.show');
        $few = array_map($count, ['group.events.show', 'group.events.member_list']);
        $this->save(array_map(fn (int $n): array => ['name' => "Slot $n", 'capacity' => 1], range(1, 20)))->assertSessionHasNoErrors();
        $count('group.events.show');

        $this->assertSame($few, array_map($count, ['group.events.show', 'group.events.member_list']));
    }

    /** As a release without slots saves its form. */
    public function test_a_capacity_beside_slots_counts_for_nothing(): void
    {
        $this->join($this->member('Aki'), 'Desk');
        GroupEvent::query()->whereKey($this->event->getKey())->update(['capacity' => 1]);

        $this->assertFalse($this->event->fresh()->isFull());
        $this->join($this->member('Ben'), 'Kitchen')->assertSessionHas('status', 'You joined the event.');
    }

    public function test_a_change_of_a_slot_is_a_change_of_the_post_and_an_administrator_reads_its_name(): void
    {
        $post = ProposedPost::standing(PostKind::Event, $this->event->getKey());
        $before = $post->version();
        $this->slot('Desk')->update(['name' => 'Garden']);

        $this->assertNotSame($before, $post->version());
        $this->assertTrue($post->holds('Garden'));
    }
}
