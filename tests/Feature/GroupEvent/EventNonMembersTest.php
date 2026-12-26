<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\GroupRole;
use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Actions\SetWaiting;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventNonMember;
use App\Models\GroupEventSlot;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** docs/internals/group-boards.md, "People without an account". */
class EventNonMembersTest extends TestCase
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
        $this->group = Group::factory()->create();
        Member::factory()->create();
        $this->organizer = $this->member();
        $this->event = GroupEvent::factory()->create([
            'group_id' => $this->group->getKey(), 'member_id' => $this->organizer->getKey(), 'name' => 'Bazaar',
            'open_date' => today()->addDays(10), 'application_deadline' => null, 'capacity' => 2,
        ]);
    }

    private function member(GroupRole $role = GroupRole::Member): Member
    {
        $member = Member::factory()->create(['locale' => 'en']);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey(), 'role' => $role]);

        return $member;
    }

    private function add(string $name, ?Member $by = null, ?GroupEventSlot $slot = null): TestResponse
    {
        return $this->actingAs($by ?? $this->organizer)->post(route('group.events.non_members.store', $this->event), ['name' => $name, 'slot_id' => $slot?->getKey()]);
    }

    private function takeOff(string $name, ?Member $by = null): TestResponse
    {
        return $this->actingAs($by ?? $this->organizer)->post(route('group.events.non_members.delete', [$this->event, GroupEventNonMember::query()->where('name', $name)->valueOrFail('id')]));
    }

    /** @return array{count: int, people: list<array{id: int, name: string, slotId: int|null}>|null} */
    private function shownTo(Member $viewer): array
    {
        $shown = [];
        $this->actingAs($viewer)->get(route('group.events.member_list', $this->event))->assertInertia(function ($page) use (&$shown): void {
            $shown = $page->toArray()['props']['nonMembers'];
        });

        return $shown;
    }

    public function test_the_organizer_and_the_groups_administrators_see_the_names_and_everybody_else_the_number(): void
    {
        $this->add('Toshi')->assertRedirect(route('group.events.member_list', $this->event))->assertSessionHasNoErrors();

        foreach ([$this->organizer, $this->member(GroupRole::Admin)] as $editor) {
            $this->assertSame(['Toshi'], array_column($this->shownTo($editor)['people'], 'name'));
        }
        foreach ([$this->member(), Member::factory()->create()] as $reader) {
            $this->assertSame(['count' => 1, 'people' => null], $this->shownTo($reader));
            foreach (['modern_default', 'classic_default'] as $look) {
                config(['openpne.surface_mode' => $look]);
                $this->get(route('group.events.member_list', $this->event))->assertOk()->assertDontSee('Toshi');
                $this->get(route('group.events.show', $this->event))->assertOk()->assertDontSee('Toshi');
            }
            config(['openpne.surface_mode' => 'modern_default']);
        }

        config(['openpne.surface_mode' => 'classic_default']);
        $this->actingAs($this->organizer)->get(route('group.events.member_list', $this->event))->assertSee('Toshi');
    }

    public function test_nobody_else_adds_or_takes_off(): void
    {
        $this->add('Toshi');
        foreach ([$this->member(), Member::factory()->create()] as $other) {
            $this->add('Ume', $other)->assertNotFound();
            $this->add('', $other)->assertNotFound();
            $this->takeOff('Toshi', $other)->assertNotFound();
        }
        $this->assertSame(['Toshi'], $this->event->nonMembers()->pluck('name')->all());
    }

    public function test_they_take_places_and_every_number_counts_them(): void
    {
        $this->add('Toshi');
        app(SetParticipation::class)($this->member(), $this->event, true);

        $this->add('Ume')->assertSessionHasErrors(['name' => 'This event is full.']);
        $late = $this->member();
        $this->actingAs($late)->post(route('group.events.participation.store', $this->event))->assertSessionHas('error', 'This event is full.');
        $this->get(route('group.events.show', $this->event))->assertInertia(fn ($page) => $page->where('event.participantCount', 2)->where('isFull', true)->etc());
        $this->get(route('group.events.index', $this->group))->assertInertia(fn ($page) => $page->where('events.data.0.participantCount', 2)->etc());
        $this->get('/dashboard')->assertInertia(fn ($page) => $page->where('groupActivity.0.participantCount', 2)->etc());
    }

    public function test_a_place_somebody_leaves_goes_to_who_waits_first(): void
    {
        $this->add('Toshi');
        $this->add('Ume');
        $waiting = $this->member();
        app(SetWaiting::class)($waiting, $this->event, true);

        $this->takeOff('Toshi')->assertRedirect();

        $this->assertTrue($this->event->isParticipant($waiting));
        $this->add('Toshi')->assertSessionHasErrors('name');
    }

    public function test_after_the_deadline_and_the_event_they_can_still_be_changed(): void
    {
        $this->add('Toshi');
        $this->add('Ume');
        app(SetWaiting::class)($waiting = $this->member(), $this->event, true);
        $this->travel(12)->days();

        $this->takeOff('Toshi');
        $this->assertFalse($this->event->isParticipant($waiting));
        $this->add('Kiku')->assertSessionHasNoErrors();

        $this->assertSame(['Ume', 'Kiku'], $this->event->nonMembers()->orderBy('id')->pluck('name')->all());
    }

    public function test_a_name_is_taken_once_and_not_blank_or_too_long(): void
    {
        $this->add(' Toshi ');
        $this->add('Toshi')->assertSessionHasErrors('name');
        $this->add('  ')->assertSessionHasErrors('name');
        $this->add(str_repeat('a', 101))->assertSessionHasErrors('name');

        $this->assertSame(['Toshi'], $this->event->nonMembers()->pluck('name')->all());
    }

    public function test_in_an_event_with_slots_they_take_part_in_one(): void
    {
        $slots = collect(['Desk', 'Kitchen'])->mapWithKeys(fn (string $name, int $at): array => [$name => $this->event->slots()->create(['name' => $name, 'capacity' => 1, 'position' => $at])]);
        $this->event->update(['capacity' => null]);

        $this->add('Toshi')->assertSessionHasErrors(['name' => 'Choose a slot of this event.']);
        $this->add('Toshi', slot: $slots['Desk'])->assertSessionHasNoErrors();
        $this->add('Ume', slot: $slots['Desk'])->assertSessionHasErrors(['name' => 'This slot is full.']);

        $this->get(route('group.events.member_list', $this->event))->assertInertia(fn ($page) => $page
            ->where('slots.0.participantCount', 1)->where('slots.1.participantCount', 0)->where('nonMembers.people.0.slotId', $slots['Desk']->getKey())->etc());

        // One who was there before the split, or changes their mind, is moved by the same press.
        $this->event->nonMembers()->create(['name' => 'Kiku']);
        $this->add('Kiku', slot: $slots['Desk'])->assertSessionHasErrors(['name' => 'This slot is full.']);
        $this->add('Kiku', slot: $slots['Kitchen'])->assertSessionHas('status', 'Changed the slot.');
        $this->assertSame([$slots['Desk']->getKey(), $slots['Kitchen']->getKey()], $this->event->nonMembers()->orderBy('id')->pluck('group_event_slot_id')->all());

        // A slot they are in is in use.
        $this->post(route('group.events.update', $this->event), [
            'name' => 'Bazaar', 'body' => 'Help', 'area' => 'Hall', 'open_date' => today()->addDays(10)->format('Y-m-d'), 'slots' => [['id' => $slots['Kitchen']->getKey(), 'name' => 'Kitchen', 'capacity' => 1]],
        ])->assertSessionHasErrors(['slots' => 'Somebody takes part in “Desk”, so it cannot be removed.']);
    }

    public function test_they_go_with_the_event_and_not_into_a_copy(): void
    {
        $this->add('Toshi');
        $this->get(route('group.events.new', [$this->group, 'copy_of' => $this->event->getKey()]))->assertOk()->assertDontSee('Toshi');

        $this->post(route('group.events.delete', $this->event))->assertRedirect();

        $this->assertSame(0, GroupEventNonMember::query()->count());
    }
}
