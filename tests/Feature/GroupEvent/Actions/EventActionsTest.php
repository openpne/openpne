<?php

namespace Tests\Feature\GroupEvent\Actions;

use App\Features\Group\GroupRole;
use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Features\GroupEvent\Actions\DeleteEventComment;
use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Files\ImageEdit;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\BodyFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EventActionsTest extends TestCase
{
    use RefreshDatabase;

    private function joined(Group $group, GroupRole $role): Member
    {
        $member = Member::factory()->create();
        GroupMember::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'role' => $role,
        ]);

        return $member;
    }

    private function formData(GroupEvent $event, array $overrides = []): GroupEventFormData
    {
        return new GroupEventFormData(
            name: $overrides['name'] ?? $event->name,
            body: $overrides['body'] ?? $event->body,
            open_date: $overrides['open_date'] ?? $event->open_date->format('Y-m-d'),
            open_date_comment: $overrides['open_date_comment'] ?? (string) $event->open_date_comment,
            area: $overrides['area'] ?? $event->area,
            application_deadline: $overrides['application_deadline'] ?? $event->application_deadline?->format('Y-m-d'),
            capacity: array_key_exists('capacity', $overrides) ? $overrides['capacity'] : $event->capacity,
            format: $overrides['format'] ?? null,
        );
    }

    private function assertFails(callable $run, GroupEventActionFailure $reason): void
    {
        try {
            $run();
            $this->fail("expected GroupEventActionException [{$reason->value}]");
        } catch (GroupEventActionException $e) {
            $this->assertSame($reason, $e->reason);
        }
    }

    public function test_create_event_sets_the_author_and_activity_timestamp(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);

        $event = app(CreateEvent::class)($author, $group, new GroupEventFormData(
            name: 'Meetup',
            body: 'Come along.',
            open_date: now()->addWeek()->format('Y-m-d'),
            open_date_comment: '19:00-',
            area: 'Shibuya',
            application_deadline: null,
            capacity: null,
        ));

        $this->assertSame($group->getKey(), $event->group_id);
        $this->assertSame($author->getKey(), $event->member_id);
        $this->assertSame('Shibuya', $event->area);
        $this->assertTrue($event->bumped_at->equalTo($event->created_at));
        $this->assertNull($event->edited_at);
    }

    public function test_create_event_is_blocked_when_posting_is_admin_only(): void
    {
        $group = Group::factory()->create(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $member = $this->joined($group, GroupRole::Member);

        $this->assertFails(
            fn () => app(CreateEvent::class)($member, $group, new GroupEventFormData(
                'No', 'Nope.', now()->addWeek()->format('Y-m-d'), '', 'Nowhere', null, null,
            )),
            GroupEventActionFailure::CannotPost,
        );
    }

    public function test_update_event_sets_edited_at_only_on_a_content_change_and_never_lifts_the_board(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        DB::table('group_events')->where('id', $event->getKey())->update([
            'updated_at' => now()->subDay(),
            'bumped_at' => now()->subDay(),
        ]);

        // No-op edit (same content) does not touch the timestamps.
        app(UpdateEvent::class)($author, $event->fresh(), $this->formData($event), ImageEdit::none());
        $this->assertTrue($event->fresh()->updated_at->lessThan(now()->subHour()));
        $this->assertNull($event->fresh()->edited_at);

        // A name change sets edited_at (and Laravel's updated_at) but leaves the board key alone.
        app(UpdateEvent::class)($author, $event->fresh(), $this->formData($event, ['name' => 'Edited']), ImageEdit::none());
        $fresh = $event->fresh();
        $this->assertSame('Edited', $fresh->name);
        $this->assertTrue($fresh->updated_at->greaterThan(now()->subMinute()));
        $this->assertTrue($fresh->edited_at->greaterThan(now()->subMinute()));
        $this->assertTrue($fresh->bumped_at->lessThan(now()->subHour()));
    }

    public function test_update_event_cannot_change_an_op3_rows_format(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create([
            'group_id' => $group->getKey(),
            'member_id' => $author->getKey(),
            'format' => BodyFormat::Op3,
        ]);

        app(UpdateEvent::class)($author, $event, $this->formData($event, ['format' => BodyFormat::Markdown]), ImageEdit::none());

        $this->assertSame(BodyFormat::Op3, $event->fresh()->format);
    }

    public function test_update_event_scheduling_only_change_moves_updated_at_but_neither_edited_at_nor_bumped_at(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        DB::table('group_events')->where('id', $event->getKey())->update([
            'updated_at' => now()->subDay(),
            'bumped_at' => now()->subDay(),
        ]);

        app(UpdateEvent::class)($author, $event->fresh(), $this->formData($event, ['capacity' => 50]), ImageEdit::none());

        $fresh = $event->fresh();
        $this->assertSame(50, $fresh->capacity);
        $this->assertTrue($fresh->updated_at->greaterThan(now()->subMinute()));
        $this->assertNull($fresh->edited_at);
        $this->assertTrue($fresh->bumped_at->lessThan(now()->subHour()));
    }

    public function test_update_event_is_blocked_for_a_non_author_non_admin(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $other = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

        $this->assertFails(
            fn () => app(UpdateEvent::class)($other, $event, $this->formData($event, ['name' => 'Hijack']), ImageEdit::none()),
            GroupEventActionFailure::CannotEdit,
        );
    }

    public function test_delete_event_removes_it_and_cascades_comments_and_participants(): void
    {
        $group = Group::factory()->create();
        $admin = $this->joined($group, GroupRole::Admin);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $admin->getKey()]);
        GroupEventComment::factory()->create(['group_event_id' => $event->getKey()]);
        $event->participants()->attach($this->joined($group, GroupRole::Member));

        (new DeleteEvent)($admin, $event);

        $this->assertDatabaseMissing('group_events', ['id' => $event->getKey()]);
        $this->assertSame(0, GroupEventComment::query()->count());
        $this->assertSame(0, DB::table('group_event_members')->count());
    }

    public function test_comments_are_numbered_per_event_and_lift_the_board_timestamp(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        DB::table('group_events')->where('id', $event->getKey())->update([
            'updated_at' => now()->subDay(),
            'bumped_at' => now()->subDay(),
        ]);

        $first = app(CreateEventComment::class)($author, $event, 'one');
        $second = app(CreateEventComment::class)($author, $event, 'two');
        $third = app(CreateEventComment::class)($author, $event, 'three');

        $this->assertSame([1, 2, 3], [$first->number, $second->number, $third->number]);
        $fresh = $event->fresh();
        $this->assertTrue($fresh->bumped_at->greaterThan(now()->subMinute()));
        $this->assertTrue($fresh->updated_at->lessThan(now()->subHour()));
    }

    public function test_an_rsvp_does_not_lift_the_event(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        DB::table('group_events')->where('id', $event->getKey())->update(['bumped_at' => now()->subDay()]);

        app(SetParticipation::class)($this->joined($group, GroupRole::Member), $event, joining: true);

        $this->assertTrue($event->fresh()->bumped_at->lessThan(now()->subHour()));
    }

    public function test_deleting_a_comment_settles_the_event_back_to_its_last_surviving_comment(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Admin);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey(), 'created_at' => '2026-03-01 09:00:00']);
        $early = GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'number' => 1, 'created_at' => '2026-03-01 10:00:00']);
        $late = GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'number' => 2, 'created_at' => '2026-03-01 11:00:00']);
        DB::table('group_events')->where('id', $event->getKey())->update(['bumped_at' => '2026-03-01 11:00:00']);

        app(DeleteEventComment::class)($author, $late);
        $this->assertTrue($event->fresh()->bumped_at->equalTo('2026-03-01 10:00:00'));

        app(DeleteEventComment::class)($author, $early);
        $this->assertTrue($event->fresh()->bumped_at->equalTo('2026-03-01 09:00:00'));
    }

    public function test_commenting_is_blocked_for_a_non_member(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $stranger = Member::factory()->create();

        $this->assertFails(
            fn () => app(CreateEventComment::class)($stranger, $event, 'intruding'),
            GroupEventActionFailure::CannotComment,
        );
    }

    public function test_delete_comment_is_blocked_for_an_unrelated_member(): void
    {
        $group = Group::factory()->create();
        $commenter = $this->joined($group, GroupRole::Member);
        $other = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey()]);
        $comment = GroupEventComment::factory()->create([
            'group_event_id' => $event->getKey(),
            'member_id' => $commenter->getKey(),
        ]);

        $this->assertFails(
            fn () => (new DeleteEventComment)($other, $comment),
            GroupEventActionFailure::CannotDeleteComment,
        );

        (new DeleteEventComment)($commenter, $comment);
        $this->assertDatabaseMissing('group_event_comments', ['id' => $comment->getKey()]);
    }

    public function test_joining_and_leaving_each_settle_when_repeated(): void
    {
        $group = Group::factory()->create();
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'capacity' => 1]);
        $member = $this->joined($group, GroupRole::Member);

        app(SetParticipation::class)($member, $event, joining: true);
        app(SetParticipation::class)($member, $event, joining: true);
        $this->assertSame(1, $event->fresh()->participantCount());

        app(SetParticipation::class)($member, $event, joining: false);
        app(SetParticipation::class)($member, $event, joining: false);
        $this->assertSame(0, $event->fresh()->participantCount());
    }

    public function test_joining_is_blocked_at_capacity(): void
    {
        $group = Group::factory()->create();
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'capacity' => 1]);
        $first = $this->joined($group, GroupRole::Member);
        $second = $this->joined($group, GroupRole::Member);

        app(SetParticipation::class)($first, $event, joining: true);

        $this->assertFails(
            fn () => app(SetParticipation::class)($second, $event, joining: true),
            GroupEventActionFailure::EventAtCapacity,
        );
        // A member already on the roster can still leave a full event.
        app(SetParticipation::class)($first, $event, joining: false);
        $this->assertSame(0, $event->fresh()->participantCount());
    }

    public function test_a_closed_event_takes_no_change_in_either_direction(): void
    {
        $group = Group::factory()->create();
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'open_date' => now()->subDays(2)]);
        $member = $this->joined($group, GroupRole::Member);

        $this->assertFails(fn () => app(SetParticipation::class)($member, $event, joining: true), GroupEventActionFailure::EventClosed);

        // Even an existing participant cannot cancel once the event has closed.
        $event->participants()->attach($member);
        $this->assertFails(fn () => app(SetParticipation::class)($member, $event, joining: false), GroupEventActionFailure::EventClosed);

        // Asking for what already holds is not a change.
        app(SetParticipation::class)($member, $event, joining: true);
        $this->assertSame(1, $event->participantCount());
    }

    public function test_the_roster_takes_no_change_once_the_deadline_has_passed(): void
    {
        $group = Group::factory()->create();
        $event = GroupEvent::factory()->create([
            'group_id' => $group->getKey(),
            'open_date' => now()->addDays(5),
            'application_deadline' => now()->subDays(2),
        ]);
        $member = $this->joined($group, GroupRole::Member);

        $this->assertFails(fn () => app(SetParticipation::class)($member, $event, joining: true), GroupEventActionFailure::EventExpired);

        $event->participants()->attach($member);
        $this->assertFails(fn () => app(SetParticipation::class)($member, $event, joining: false), GroupEventActionFailure::EventExpired);
    }

    public function test_participation_requires_membership(): void
    {
        $group = Group::factory()->create();
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey()]);
        $stranger = Member::factory()->create();

        $this->assertFails(
            fn () => app(SetParticipation::class)($stranger, $event, joining: true),
            GroupEventActionFailure::NotMember,
        );
    }

    public function test_a_sub_admin_deletes_another_members_event_and_comment_where_a_plain_member_cannot(): void
    {
        $group = Group::factory()->create();
        $author = $this->joined($group, GroupRole::Member);
        $subAdmin = $this->joined($group, GroupRole::SubAdmin);
        $other = $this->joined($group, GroupRole::Member);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        $comment = GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $author->getKey()]);

        $this->assertFails(fn () => (new DeleteEvent)($other, $event), GroupEventActionFailure::CannotDelete);
        $this->assertFails(fn () => (new DeleteEventComment)($other, $comment), GroupEventActionFailure::CannotDeleteComment);
        $this->assertDatabaseHas('group_event_comments', ['id' => $comment->getKey()]);
        $this->assertDatabaseHas('group_events', ['id' => $event->getKey()]);

        (new DeleteEventComment)($subAdmin, $comment);
        $this->assertDatabaseMissing('group_event_comments', ['id' => $comment->getKey()]);

        (new DeleteEvent)($subAdmin, $event);
        $this->assertDatabaseMissing('group_events', ['id' => $event->getKey()]);
    }
}
