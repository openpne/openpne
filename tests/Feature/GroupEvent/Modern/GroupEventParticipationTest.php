<?php

namespace Tests\Feature\GroupEvent\Modern;

use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupEventParticipationTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
        $this->group = Group::factory()->create();
    }

    private function joined(): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    private function event(array $attributes = []): GroupEvent
    {
        return GroupEvent::factory()->create(['group_id' => $this->group->getKey(), ...$attributes]);
    }

    public function test_a_member_joins_and_cancels_without_a_comment(): void
    {
        $event = $this->event();

        $this->actingAs($this->joined())->post(route('group.events.participation.store', $event))
            ->assertRedirect(route('group.events.show', $event))
            ->assertSessionHas('status', __('You joined the event.'));
        $this->get(route('group.events.show', $event))->assertInertia(fn ($page) => $page
            ->where('isParticipant', true)
            ->where('event.participantCount', 1)
            ->where('thread.total', 0));

        $this->post(route('group.events.participation.delete', $event))
            ->assertRedirect(route('group.events.show', $event))
            ->assertSessionHas('status', __('You left the event.'));
        $this->get(route('group.events.show', $event))->assertInertia(fn ($page) => $page
            ->where('isParticipant', false)
            ->where('event.participantCount', 0)
            ->where('thread.total', 0));
    }

    public function test_joining_twice_keeps_the_member_in(): void
    {
        $event = $this->event(['capacity' => 1]);
        $this->actingAs($this->joined());

        foreach (range(1, 2) as $press) {
            $this->post(route('group.events.participation.store', $event))->assertSessionHas('status', __('You joined the event.'));
        }

        $this->assertSame(1, $event->participantCount());
    }

    public function test_a_full_event_refuses_with_a_message(): void
    {
        $event = $this->event(['capacity' => 1]);
        $event->participants()->attach($this->joined());

        $this->actingAs($this->joined())->post(route('group.events.participation.store', $event))
            ->assertRedirect(route('group.events.show', $event))
            ->assertSessionHas('error', __('This event is full.'));
        $this->assertSame(1, $event->participantCount());
    }

    public function test_a_member_outside_the_group_can_neither_join_nor_cancel(): void
    {
        $event = $this->event();
        $left = Member::factory()->create();
        $event->participants()->attach($left);

        $this->actingAs(Member::factory()->create())->post(route('group.events.participation.store', $event))->assertNotFound();
        $this->actingAs($left)->post(route('group.events.participation.delete', $event))->assertNotFound();
        $this->assertSame(1, $event->participantCount());
    }
}
