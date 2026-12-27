<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Support\Feature;
use PHPUnit\Framework\Attributes\DataProvider;

/** Every route applies the rules of EventAccessTest, and its every refusal is a 404 that changes nothing. */
class EventRefusalsTest extends GroupEventTestCase
{
    /** @return iterable<string, array{string}> */
    public static function surfaces(): iterable
    {
        yield 'Classic' => ['classic_default'];
        yield 'Modern' => ['modern_default'];
    }

    #[DataProvider('surfaces')]
    public function test_someone_outside_a_members_only_group_finds_nothing(string $surface): void
    {
        config(['openpne.surface_mode' => $surface]);
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $event = $this->event();

        $this->actingAs(Member::factory()->create());
        $this->get(route('group.events.index', $this->group))->assertNotFound();
        $this->get(route('group.events.show', $event))->assertNotFound();
        $this->get(route('group.events.member_list', $event))->assertNotFound();
        $this->get(route('group.events.calendar', $event))->assertNotFound();
    }

    public function test_someone_outside_the_group_writes_nothing_and_is_not_told_what_was_wrong_with_it(): void
    {
        $event = $this->event();
        $left = Member::factory()->create();
        $event->participants()->attach($left);

        $this->actingAs($left);
        $this->get(route('group.events.new', $this->group))->assertNotFound();
        $this->post(route('group.events.store', $this->group), $this->form())->assertNotFound();
        $this->post(route('group.events.store', $this->group), ['name' => ''])->assertNotFound();
        $this->post(route('group.events.comment.store', $event), ['body' => 'Sneaking in'])->assertNotFound();
        $this->post(route('group.events.comment.store', $event), ['body' => ''])->assertNotFound();
        $this->post(route('group.events.participation.delete', $event))->assertNotFound();
        $this->assertTrue($event->isParticipant($left));

        $this->actingAs($stranger = Member::factory()->create());
        $this->post(route('group.events.participation.store', $event))->assertNotFound();
        $this->assertFalse($event->isParticipant($stranger));

        $this->assertDatabaseCount('group_events', 1);
        $this->assertDatabaseCount('group_event_comments', 0);
    }

    #[DataProvider('surfaces')]
    public function test_a_member_changes_nothing_of_another_members(string $surface): void
    {
        config(['openpne.surface_mode' => $surface]);
        $author = $this->joined();
        $event = $this->event(['member_id' => $author->getKey(), 'name' => 'As it was']);
        $comment = $this->comment($event, $author);

        $this->actingAs($this->joined());
        $this->get(route('group.events.edit', $event))->assertNotFound();
        $this->post(route('group.events.update', $event), $this->form())->assertNotFound();
        $this->post(route('group.events.update', $event), ['name' => ''])->assertNotFound();
        $this->get(route('group.events.delete.show', $event))->assertNotFound();
        $this->post(route('group.events.delete', $event))->assertNotFound();
        $this->get(route('group.events.comment.delete.show', $comment))->assertNotFound();
        $this->post(route('group.events.comment.delete', $comment))->assertNotFound();

        $this->assertSame('As it was', $event->fresh()->name);
        $this->assertModelExists($comment);
    }

    public function test_where_only_admins_post_a_member_is_refused_the_form_and_the_post(): void
    {
        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);

        $this->actingAs($this->joined());
        $this->get(route('group.events.new', $this->group))->assertNotFound();
        $this->post(route('group.events.store', $this->group), $this->form())->assertNotFound();
        $this->assertSame(0, GroupEvent::count());

        $this->actingAs($this->joined(GroupRole::Admin))->get(route('group.events.new', $this->group))->assertOk()
            ->assertSee('id="page_communityEvent_new"', false);
    }

    public function test_an_address_that_names_no_event_is_not_found(): void
    {
        $this->actingAs(Member::factory()->create());

        $this->get('/events/999999')->assertNotFound();
        $this->get('/events/search')->assertNotFound();
    }

    #[DataProvider('surfaces')]
    public function test_the_list_goes_with_the_feature(string $surface): void
    {
        config(['openpne.surface_mode' => $surface]);
        $this->setSnsSetting(Feature::GroupEvent->settingKey(), false);

        $this->actingAs($this->joined())->get('/events')->assertNotFound();
    }

    /** The pages a button leads to, for each who is given the button by another right than having written the event. */
    #[DataProvider('surfaces')]
    public function test_each_who_may_change_something_of_anothers_gets_through_to_it(string $surface): void
    {
        config(['openpne.surface_mode' => $surface]);
        // Modern asks on the event's own page, and sends whoever comes to the page that asks back there.
        $asked = $surface === 'classic_default' ? 200 : 302;
        $event = $this->event(['member_id' => $this->joined()->getKey(), 'name' => 'Before']);
        [$theirs, $mine] = [$this->comment($event, $event->member), $this->comment($event, $commenter = $this->joined())];
        [$admin, $subAdmin] = [$this->joined(GroupRole::Admin), $this->joined(GroupRole::SubAdmin)];

        $this->actingAs($admin)->get(route('group.events.edit', $event))->assertOk();
        $this->post(route('group.events.update', $event), $this->form(['name' => 'By the admin']))->assertRedirect(route('group.events.show', $event));
        $this->assertSame('By the admin', $event->fresh()->name);

        $this->actingAs($commenter)->get(route('group.events.comment.delete.show', $mine))->assertStatus($asked);
        $this->post(route('group.events.comment.delete', $mine))->assertRedirect(route('group.events.show', $event));
        $this->assertModelMissing($mine);

        $this->actingAs($subAdmin)->get(route('group.events.edit', $event))->assertNotFound();
        $this->get(route('group.events.comment.delete.show', $theirs))->assertStatus($asked);
        $this->get(route('group.events.delete.show', $event))->assertStatus($asked);
        $this->post(route('group.events.delete', $event))->assertRedirect(route('group.show', $this->group));
        $this->assertModelMissing($event);
    }
}
