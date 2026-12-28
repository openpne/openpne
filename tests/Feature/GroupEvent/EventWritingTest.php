<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\GroupRole;
use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Features\GroupEvent\Actions\DeleteEventComment;
use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupTopic\TopicPostAuthority;
use App\Files\ImageEdit;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Support\BodyFormat;
use Illuminate\Support\Facades\DB;

/** Events and comments made, changed and deleted, and the times that go with it. */
class EventWritingTest extends GroupEventTestCase
{
    private const string BEFORE = '2026-10-01 09:00:00';

    /** @return array{?string, string, string} edited_at, updated_at, bumped_at */
    private function times(GroupEvent $event): array
    {
        $event = $event->fresh();

        return [$event->edited_at?->toDateTimeString(), $event->updated_at->toDateTimeString(), $event->bumped_at->toDateTimeString()];
    }

    private function eventOf(int $authorId): GroupEvent
    {
        return $this->event(['member_id' => $authorId, 'created_at' => self::BEFORE, 'updated_at' => self::BEFORE]);
    }

    public function test_an_event_goes_from_the_form_to_the_row_and_back_out(): void
    {
        $this->actingAs($author = $this->joined());

        $response = $this->post(route('group.events.store', $this->group), $this->form(['open_time' => '07:05', 'capacity' => 20, 'application_deadline' => '2026-10-16', 'format' => 'markdown']));
        $event = GroupEvent::sole();
        $response->assertRedirect(route('group.events.show', $event));
        $this->assertSame([
            'group_id' => $this->group->getKey(), 'member_id' => $author->getKey(), 'name' => 'Morning run', 'body' => 'Meet at the gate.',
            'open_time' => '07:05', 'open_date_comment' => 'Rain or shine', 'area' => 'Yoyogi Park', 'capacity' => 20,
        ], $event->only(['group_id', 'member_id', 'name', 'body', 'open_time', 'open_date_comment', 'area', 'capacity']));
        $this->assertSame(['2026-10-17', '2026-10-16', BodyFormat::Markdown], [$event->open_date->toDateString(), $event->application_deadline->toDateString(), $event->format]);
        $this->assertSame([null, self::NOON, self::NOON], $this->times($event));
        // As stored: an engine that adds seconds would sort a copied site's events wrongly.
        $this->assertSame('07:05', DB::table('group_events')->value('open_time'));

        // A form opened before the site had the field sends no start time, and that keeps it.
        $this->post(route('group.events.update', $event), $this->form(['name' => 'Evening run', 'area' => 'Osaka', 'application_deadline' => '2026-10-15', 'capacity' => '9']))->assertRedirect(route('group.events.show', $event));
        $this->assertSame(['Evening run', 'Osaka', '07:05', 9], array_values($event->refresh()->only(['name', 'area', 'open_time', 'capacity'])));

        $this->post(route('group.events.update', $event), $this->form(['open_time' => '', 'application_deadline' => '', 'capacity' => '']))->assertSessionHasNoErrors();
        $this->assertSame([null, null, null], array_values($event->refresh()->only(['open_time', 'application_deadline', 'capacity'])));

        $this->post(route('group.events.delete', $event))->assertRedirect(route('group.show', $this->group));
        $this->assertModelMissing($event);
    }

    public function test_an_edit_is_marked_when_the_words_change_and_never_lifts_the_event(): void
    {
        $author = $this->joined();
        $event = $this->eventOf($author->getKey());
        $save = fn (mixed ...$changes) => app(UpdateEvent::class)($author, $event->fresh(), $this->data($event, ...$changes), ImageEdit::none());

        $save();
        $this->assertSame([null, self::BEFORE, self::BEFORE], $this->times($event), 'nothing changed');

        $save(capacity: 50);
        $this->assertSame(50, $event->fresh()->capacity);
        $this->assertSame([null, self::NOON, self::BEFORE], $this->times($event), 'the arrangements alone');

        $save(name: 'Edited');
        $this->assertSame('Edited', $event->fresh()->name);
        $this->assertSame([self::NOON, self::NOON, self::BEFORE], $this->times($event));
    }

    /** Each page loads the event before it waits for the other's save. */
    public function test_a_save_that_waited_for_another_stands_whole(): void
    {
        $author = $this->joined();
        $event = $this->eventOf($author->getKey());
        $waiting = $event->fresh();
        $capacity = $event->capacity;

        app(UpdateEvent::class)($author, $event, $this->data($event, name: 'First', capacity: 50), ImageEdit::none());
        app(UpdateEvent::class)($author, $waiting, $this->data($waiting, name: 'Second'), ImageEdit::none());

        $this->assertSame(['Second', $capacity], [$event->fresh()->name, $event->fresh()->capacity]);
    }

    public function test_a_body_from_openpne3_keeps_its_format(): void
    {
        $author = $this->joined();
        $event = $this->event(['member_id' => $author->getKey(), 'format' => BodyFormat::Op3]);

        app(UpdateEvent::class)($author, $event, $this->data($event, format: BodyFormat::Markdown), ImageEdit::none());

        $this->assertSame(BodyFormat::Op3, $event->fresh()->format);
    }

    public function test_the_actions_refuse_whom_the_rules_refuse(): void
    {
        [$author, $other] = [$this->joined(), $this->joined()];
        $event = $this->event(['member_id' => $author->getKey()]);
        $comment = $this->comment($event, $author);

        $this->assertRefused(GroupEventActionFailure::CannotEdit, fn () => app(UpdateEvent::class)($other, $event, $this->data($event, name: 'Hijack'), ImageEdit::none()));
        $this->assertRefused(GroupEventActionFailure::CannotDelete, fn () => (new DeleteEvent)($other, $event));
        $this->assertRefused(GroupEventActionFailure::CannotDeleteComment, fn () => (new DeleteEventComment)($other, $comment));
        $this->group->update(['topic_post_authority' => TopicPostAuthority::AdminsOnly]);
        $this->assertRefused(GroupEventActionFailure::CannotPost, fn () => app(CreateEvent::class)($author, $this->group, $this->data()));

        $this->assertModelExists($event);
        $this->assertModelExists($comment);
    }

    public function test_a_sub_admin_deletes_another_members_comment_and_event_and_all_that_hangs_on_it(): void
    {
        $event = $this->event(['member_id' => $this->joined()->getKey()]);
        [$comment, $left] = [$this->comment($event, $event->member), $this->comment($event, $event->member)];
        $event->participants()->attach($this->joined());
        $this->actingAs($this->joined(GroupRole::SubAdmin));

        $this->get(route('group.events.edit', $event))->assertNotFound();
        $this->post(route('group.events.comment.delete', $comment))->assertRedirect(route('group.events.show', $event));
        $this->assertModelMissing($comment);
        $this->assertModelExists($left);

        $this->post(route('group.events.delete', $event))->assertRedirect(route('group.show', $this->group));
        $this->assertModelMissing($event);
        $this->assertDatabaseCount('group_event_comments', 0);
        $this->assertDatabaseCount('group_event_members', 0);
    }

    public function test_comments_are_numbered_and_lift_the_event_and_a_deleted_one_lets_it_back(): void
    {
        $author = $this->joined();
        $event = $this->eventOf($author->getKey());
        $comments = [];
        foreach (['2026-10-10 10:00:00', '2026-10-10 11:00:00', self::NOON] as $at) {
            $this->travelTo($at);
            $comments[] = app(CreateEventComment::class)($author, $event, 'x');
            $this->assertSame([null, self::BEFORE, $at], $this->times($event));
        }
        $this->assertSame([1, 2, 3], array_column($comments, 'number'));

        foreach (['2026-10-10 11:00:00', '2026-10-10 10:00:00', self::BEFORE] as $lastActivity) {
            app(DeleteEventComment::class)($author, array_pop($comments));
            $this->assertSame($lastActivity, $this->times($event)[2]);
        }
    }

    public function test_a_members_withdrawal_leaves_what_they_wrote(): void
    {
        $author = $this->joined();
        $event = $this->event(['member_id' => $author->getKey()]);
        $comment = $this->comment($event, $author);
        $this->assertTrue($this->group->events()->sole()->is($event));
        $this->assertTrue($event->comments()->sole()->is($comment));
        $this->assertTrue($event->member->is($author) && $comment->member->is($author) && $comment->event->is($event));

        $author->delete();

        $this->assertNull($event->refresh()->member_id);
        $this->assertNull($comment->refresh()->member_id);
        $event->participants()->attach($this->joined());
        $event->delete();
        $this->assertModelMissing($comment);
        $this->assertSame(0, GroupEventMember::count());
    }
}
