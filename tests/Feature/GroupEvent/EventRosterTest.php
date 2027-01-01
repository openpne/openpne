<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\Post\Actions\CreateComment;
use App\Features\Post\Exceptions\PostActionFailure;
use App\Models\GroupEvent;
use App\Models\Member;

/** Joining and leaving: by Modern's buttons, and with a comment as Classic and OpenPNE 3 do it. */
class EventRosterTest extends GroupEventTestCase
{
    private function press(string $button, GroupEvent $event, ?Member $member = null): void
    {
        app(SetParticipation::class)($member ?? $this->joined(), $event, joining: $button === 'join');
    }

    public function test_an_event_closes_a_day_after_its_date_and_its_roster_a_day_after_the_deadline(): void
    {
        $this->travelTo('2026-10-09 23:00:00');
        $event = new GroupEvent(['open_date' => '2026-10-09']);
        $this->assertFalse($event->isClosed());
        $this->assertFalse($event->isExpired(), 'no deadline');
        $event->application_deadline = '2026-10-09';
        $this->assertFalse($event->isExpired());

        $this->travelTo('2026-10-10 00:00:00');
        $this->assertFalse($event->isClosed());
        $this->assertFalse($event->isExpired());

        $this->travelTo('2026-10-10 00:00:01');
        $this->assertTrue($event->isClosed());
        $this->assertTrue($event->isExpired());
    }

    public function test_a_press_repeated_changes_nothing_more(): void
    {
        $event = $this->event(['capacity' => 1, 'bumped_at' => '2026-10-01 00:00:00']);
        $member = $this->joined();

        $this->press('join', $event, $member);
        $this->press('join', $event, $member);
        $this->assertTrue($event->isParticipant($member));
        $this->assertSame(1, $event->participantCount());
        $this->assertTrue($event->isFull());

        $this->press('leave', $event, $member);
        $this->press('leave', $event, $member);
        $this->assertSame(0, $event->participantCount());
        $this->assertFalse($event->isFull());
        $this->assertSame('2026-10-01 00:00:00', $event->fresh()->bumped_at->toDateTimeString(), 'the board is lifted by comments alone');
    }

    public function test_the_last_place_is_given_once_and_no_capacity_is_no_limit(): void
    {
        $event = $this->event(['capacity' => 2]);
        $this->press('join', $event, $first = $this->joined());
        $this->assertFalse($event->isFull());
        $this->press('join', $event);

        $this->assertRefused(GroupEventActionFailure::EventAtCapacity, fn () => $this->press('join', $event));
        $this->press('leave', $event, $first);
        $this->assertSame(1, $event->participantCount());

        $open = $this->event(['capacity' => null]);
        $this->press('join', $open);
        $this->assertFalse($open->isFull());
    }

    public function test_a_roster_that_is_shut_takes_no_change_either_way(): void
    {
        $over = ['open_date' => '2026-10-08'];
        $late = ['open_date' => '2026-10-15', 'application_deadline' => '2026-10-08'];

        foreach ([[$over, GroupEventActionFailure::EventClosed], [$late, GroupEventActionFailure::EventExpired]] as [$dates, $reason]) {
            $event = $this->event($dates);
            $event->participants()->attach($in = $this->joined());

            $this->assertRefused($reason, fn () => $this->press('join', $event));
            $this->assertRefused($reason, fn () => $this->press('leave', $event, $in));
            $this->press('join', $event, $in); // What already holds is no change.
            $this->assertSame(1, $event->participantCount());
        }
    }

    public function test_only_members_of_the_group_take_part_and_comment(): void
    {
        $event = $this->event();
        $stranger = Member::factory()->create();

        $this->assertRefused(GroupEventActionFailure::NotMember, fn () => $this->press('join', $event, $stranger));
        $this->assertRefused(PostActionFailure::CannotComment, fn () => app(CreateComment::class)($stranger, $event, 'intruding'));
    }

    public function test_moderns_buttons_join_and_leave_without_a_comment(): void
    {
        $this->modern();
        $event = $this->event(['capacity' => 1]);
        $page = route('group.events.show', $event);
        $this->actingAs($member = $this->joined());

        $this->post(route('group.events.participation.store', $event))->assertRedirect($page)->assertSessionHas('status', 'You joined the event.');
        $this->assertTrue($event->isParticipant($member));
        // Pressed twice, though the member took the last place.
        $this->post(route('group.events.participation.store', $event))->assertRedirect($page)->assertSessionMissing('error');
        $this->assertTrue($event->isParticipant($member));

        $this->actingAs($this->joined())->post(route('group.events.participation.store', $event))
            ->assertRedirect($page)->assertSessionHas('error', 'This event is full.');
        $this->assertSame(1, $event->participantCount());

        $this->actingAs($member)->post(route('group.events.participation.delete', $event))->assertRedirect($page)->assertSessionHas('status', 'You left the event.');
        $this->assertSame(0, $event->participantCount());
        $this->assertDatabaseCount('group_event_comments', 0);
    }

    public function test_a_comment_turns_the_roster_unless_it_was_sent_as_a_comment_only(): void
    {
        $event = $this->event(['capacity' => 1]);
        $this->actingAs($member = $this->joined());
        $send = fn (array $input) => $this->post(route('group.events.comment.store', $event), $input);

        $send(['body' => 'A note.', 'comment' => 'Add a comment only'])->assertRedirect(route('group.events.show', $event))->assertSessionHas('status', 'Comment posted.');
        $this->assertSame(0, $event->participantCount());

        $send(['body' => 'Count me in!', 'participate' => 'Participate in this event'])->assertRedirect(route('group.events.show', $event))->assertSessionHas('status', 'You joined the event.');
        $this->assertTrue($event->isParticipant($member));

        // The buttons are OpenPNE 3's, each shown only while it can be pressed.
        $this->get(route('group.events.show', $event))->assertSee('name="cancel" class="input_submit" value="Cancel participation"', false)->assertDontSee('name="participate"', false);
        $this->actingAs($this->joined())->get(route('group.events.show', $event))->assertDontSee('name="cancel"', false)->assertDontSee('name="participate"', false);
        $this->actingAs($member);

        $send(['body' => 'Sorry.', 'cancel' => 'Cancel participation'])->assertSessionHas('status', 'You left the event.');
        $this->assertSame(0, $event->participantCount());
        $this->get(route('group.events.show', $event))->assertSee('name="participate" class="input_submit" value="Participate in this event"', false);

        $send(['body' => 'After all.'])->assertSessionHas('status', 'You joined the event.');
        $this->assertSame(1, $event->participantCount(), 'the button is not named');

        $send(['participate' => 'Participate in this event'])->assertSessionHasErrors('body');
        $this->assertSame(1, $event->participantCount(), 'refused before the roster is turned');

        $this->assertSame(
            [[1, 'A note.'], [2, 'Count me in!'], [3, 'Sorry.'], [4, 'After all.']],
            $event->comments()->where('member_id', $member->getKey())->orderBy('id')->get()->map(fn ($comment) => [$comment->number, $comment->body])->all(),
        );
    }

    public function test_a_comment_that_cannot_join_is_not_kept_either(): void
    {
        $full = $this->event(['capacity' => 1]);
        $full->participants()->attach($this->joined());
        $over = $this->event(['open_date' => '2026-10-08']);
        $this->actingAs($this->joined());

        $this->post(route('group.events.comment.store', $full), ['body' => 'Room for one more?'])
            ->assertRedirect(route('group.events.show', $full))->assertSessionHas('error', 'This event is full.');
        $this->post(route('group.events.comment.store', $over), ['body' => 'Too late'])
            ->assertRedirect(route('group.events.show', $over))->assertSessionHas('error');
        $this->assertSame([1, 0], [$full->participantCount(), $over->participantCount()]);
        $this->assertDatabaseCount('group_event_comments', 0);

        $this->post(route('group.events.comment.store', $over), ['body' => 'It was fun!', 'comment' => '1'])->assertSessionHas('status');
        $this->assertDatabaseCount('group_event_comments', 1);
    }

    public function test_a_classic_button_pressed_twice_does_what_it_says(): void
    {
        $event = $this->event();
        $this->actingAs($member = $this->joined());
        $press = fn (string $button) => $this->post(route('group.events.comment.store', $event), ['body' => 'Hello.', $button => 'x']);

        $press('participate');
        $press('participate')->assertSessionHas('status', 'You joined the event.');
        $this->assertTrue($event->isParticipant($member));

        $press('cancel');
        $press('cancel')->assertSessionHas('status', 'You left the event.');
        $this->assertFalse($event->isParticipant($member));
    }
}
