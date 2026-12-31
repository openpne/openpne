<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\Actions\QuitGroup;
use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Actions\SetWaiting;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Notifications\NotificationPreview;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Models\GroupEventWait;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use App\Support\LocalizedDate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ActsAsAdmin;
use Tests\TestCase;

class EventWaitingListTest extends TestCase
{
    use ActsAsAdmin;
    use RefreshDatabase;

    private Group $group;

    private Member $organizer;

    private Member $first;

    private GroupEvent $event;

    /** An event for one, with one in it. */
    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
        app()->setLocale('en');

        $this->group = Group::factory()->create(['name' => 'Book club']);
        Member::factory()->create();
        $this->organizer = $this->member('Olga');
        $this->first = $this->member('Fay');
        $this->event = GroupEvent::factory()->create([
            'group_id' => $this->group->getKey(), 'member_id' => $this->organizer->getKey(),
            'name' => 'Meetup', 'body' => 'x', 'open_date' => now()->addDays(10), 'application_deadline' => now()->addDays(5), 'area' => 'Library', 'capacity' => 1,
        ]);
        app(SetParticipation::class)($this->first, $this->event, true);
    }

    private function member(string $name): Member
    {
        $member = Member::factory()->create(['name' => $name, 'locale' => 'en']);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    private function waiter(string $name): Member
    {
        $member = $this->member($name);
        $this->assertFalse(app(SetWaiting::class)($member, $this->event, true));

        return $member;
    }

    /** @return list<string> */
    private function in(): array
    {
        return $this->event->participants()->orderBy('group_event_members.id')->pluck('name')->all();
    }

    /** @return list<string> */
    private function waiting(): array
    {
        return EventWaitingList::of($this->event->fresh())->with('member')->get()->pluck('member.name')->all();
    }

    /** @return list<string> */
    private function newsOf(Member $member): array
    {
        return array_column($this->actingAs($member)->get('/notifications')->viewData('page')['props']['feed']['data'], 'label');
    }

    private function save(array $changes): TestResponse
    {
        return $this->actingAs($this->organizer)->post(route('group.events.update', $this->event), [
            'name' => 'Meetup', 'body' => 'x', 'area' => 'Library', 'open_date_comment' => '',
            'open_date' => $this->event->open_date->format('Y-m-d'), 'application_deadline' => $this->event->application_deadline->format('Y-m-d'), 'capacity' => 1,
            ...$changes,
        ])->assertSessionHasNoErrors();
    }

    public function test_a_member_goes_on_the_list_of_a_full_event_and_off_it(): void
    {
        $this->waiter('Aki');
        $ben = $this->member('Ben');

        foreach (range(1, 2) as $press) {
            $this->actingAs($ben)->post(route('group.events.waiting.store', $this->event))
                ->assertRedirect(route('group.events.show', $this->event))->assertSessionHas('status', 'You joined the waiting list.');
        }
        $this->get(route('group.events.show', $this->event))->assertInertia(fn ($page) => $page
            ->where('isParticipant', false)->where('isFull', true)->where('waitingCount', 2)->where('waitingPosition', 2)->where('event.participantCount', 1));
        $this->get(route('group.events.member_list', $this->event))->assertInertia(fn ($page) => $page
            ->where('waitingCount', 2)->where('waiting.0.name', 'Aki')->where('waiting.1.name', 'Ben'));

        $this->post(route('group.events.waiting.delete', $this->event))->assertSessionHas('status', 'You left the waiting list.');
        $this->assertSame(['Aki'], $this->waiting());
        $this->assertSame(['Fay'], $this->in());
    }

    public function test_a_place_left_free_by_a_process_that_was_stopped_is_given_when_the_event_is_opened(): void
    {
        $aki = $this->waiter('Aki');
        $this->waiter('Ben');
        $reader = $this->member('Rie');
        $page = route('group.events.show', $this->event);
        // The cancellation is committed, and the process ended before it gave the place.
        $this->event->participants()->detach($this->first);

        // Within a minute of an edit it is the edit that gives the places.
        $this->actingAs($reader)->get($page)->assertOk();
        $this->assertSame([], $this->in());

        $this->travel(61)->seconds();
        $this->actingAs($reader)->get($page)->assertInertia(fn ($page) => $page
            ->where('isFull', true)->where('waitingCount', 1)->where('event.participantCount', 1));
        $this->assertSame(['Aki'], $this->in());
        $this->assertSame(['Ben'], $this->waiting());
        $this->assertCount(1, $this->newsOf($aki));

        $this->actingAs($reader)->get($page)->assertOk();
        $this->assertSame(['Aki'], $this->in());
    }

    public function test_who_gets_a_place_by_opening_the_event_still_finds_the_notice_unread(): void
    {
        $aki = $this->waiter('Aki');
        $this->event->participants()->detach($this->first);
        $this->travel(61)->seconds();

        $this->actingAs($aki)->get(route('group.events.show', $this->event))->assertInertia(fn ($page) => $page->where('isParticipant', true));
        $this->assertSame(1, $aki->unreadNotifications()->count());
    }

    public function test_looking_for_a_place_left_free_costs_the_same_for_two_slots_and_for_twenty(): void
    {
        $list = app(EventWaitingList::class);
        $count = function (int $slots) use ($list): int {
            $event = GroupEvent::factory()->create(['group_id' => $this->event->group_id, 'open_date' => today()->addDays(7), 'updated_at' => now()->subHour()]);
            foreach (range(1, $slots) as $n) {
                $slot = $event->slots()->create(['name' => "Slot {$n}", 'capacity' => 1, 'position' => $n]);
                $event->participants()->attach($this->member("In {$slots}-{$n}"), ['group_event_slot_id' => $slot->getKey()]);
                GroupEventWait::create(['group_event_id' => $event->getKey(), 'member_id' => $this->member("Waits {$slots}-{$n}")->getKey(), 'group_event_slot_id' => $slot->getKey()]);
            }
            $event = $event->fresh();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertFalse($list->fillLeftFree($event));
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $this->assertSame($count(2), $count(20));
    }

    public function test_opening_an_event_whose_deadline_has_passed_gives_no_place(): void
    {
        $this->waiter('Aki');
        $this->event->participants()->detach($this->first);
        $this->travel(6)->days();

        $this->actingAs($this->organizer)->get(route('group.events.show', $this->event))->assertOk();
        $this->assertSame([], $this->in());
    }

    public function test_a_cancellation_gives_the_place_to_the_first_who_waits_and_tells_them_and_the_organizer(): void
    {
        [$aki, $ben] = [$this->waiter('Aki'), $this->waiter('Ben')];
        $this->newsOf($this->organizer);
        $this->organizer->notifications()->delete();

        $this->actingAs($this->first)->post(route('group.events.participation.delete', $this->event));

        $this->assertSame(['Aki'], $this->in());
        $this->assertSame(['Ben'], $this->waiting());
        $this->assertSame(['A place opened in an event you waited for in Book club, and you are taking part now.'], $this->newsOf($aki));
        $this->assertSame([], $this->newsOf($ben));
        $this->assertSame(['Participants of your event in Book club: 1 joined, 1 canceled.'], $this->newsOf($this->organizer));
    }

    public function test_the_mail_says_when_and_where_and_can_be_turned_off(): void
    {
        [$aki, $ben] = [$this->waiter('Aki'), $this->waiter('Ben')];
        $ben->setNotificationSetting(NotificationKind::GroupEventPlaceGiven, NotificationChannel::Mail, false);
        $sent = fn (Member $member): array => Mail::getSymfonyTransport()->messages()
            ->map(fn ($message) => $message->getOriginalMessage())
            ->filter(fn ($mail): bool => $mail->getTo()[0]->getAddress() === $member->email)
            ->map(fn ($mail): string => $mail->getSubject().' '.$mail->getTextBody())->values()->all();

        // The same edit moves the event, which is told once.
        $this->save(['capacity' => 3, 'area' => 'Hall']);

        $this->assertCount(1, $sent($aki));
        $this->assertStringContainsString('You are taking part: Meetup', $sent($aki)[0]);
        $this->assertStringContainsString('Place: Hall', $sent($aki)[0]);
        $this->assertSame([], $sent($ben));
        $this->assertSame(['Fay', 'Aki', 'Ben'], $this->in());
    }

    public function test_one_who_is_in_now_reads_no_place_of_an_event_that_has_none(): void
    {
        $aki = $this->waiter('Aki');
        $this->event->update(['area' => '', 'open_date_comment' => '']);

        $this->actingAs($this->first)->post(route('group.events.participation.delete', $this->event));

        $this->assertSame("Meetup\n".LocalizedDate::date($this->event->open_date), NotificationPreview::for($aki->notifications()->sole()->data, $aki)->excerpt());
    }

    public function test_a_higher_capacity_takes_as_many_as_it_adds_and_none_takes_all(): void
    {
        foreach (['Aki', 'Ben', 'Chie', 'Dan'] as $name) {
            $this->waiter($name);
        }

        $this->save(['capacity' => 2]);
        $this->assertSame(['Fay', 'Aki'], $this->in());

        $this->save(['capacity' => 1]);
        $this->assertSame(['Fay', 'Aki'], $this->in());

        $this->save(['capacity' => '']);
        $this->assertSame(['Fay', 'Aki', 'Ben', 'Chie', 'Dan'], $this->in());
        $this->assertSame(0, GroupEventWait::query()->count());
    }

    public function test_canceling_with_a_comment_on_classic_gives_the_place_too(): void
    {
        $aki = $this->waiter('Aki');

        $this->actingAs($this->first)->post(route('group.events.comment.store', $this->event), ['body' => 'Sorry', 'cancel' => '1']);

        $this->assertSame(['Aki'], $this->in());
        $this->assertContains('A place opened in an event you waited for in Book club, and you are taking part now.', $this->newsOf($aki));
    }

    /** From a page opened while they took part. */
    public function test_canceling_while_waiting_ends_the_waiting(): void
    {
        $waiter = $this->waiter('Aki');

        $this->actingAs($waiter)->post(route('group.events.comment.store', $this->event), ['body' => 'I cannot come', 'cancel' => 'x'])->assertSessionHas('status', 'You left the event.');

        $this->assertDatabaseCount('group_event_waits', 0);
    }

    public function test_an_administrators_removal_and_a_withdrawal_give_the_place(): void
    {
        $this->waiter('Aki');
        $ben = $this->waiter('Ben');
        $this->waiter('Chie');

        $this->actingAsAdmin()->delete('/admin/posts/participants/'.GroupEventMember::query()->sole()->id);
        $this->assertSame(['Aki'], $this->in());

        app(WithdrawMember::class)($ben);
        $this->assertSame(['Chie'], $this->waiting());

        app(WithdrawMember::class)(Member::query()->where('name', 'Aki')->sole());
        $this->assertSame(['Chie'], $this->in());
    }

    public function test_who_left_the_group_or_is_locked_out_is_passed_over_and_keeps_the_turn(): void
    {
        $aki = $this->waiter('Aki');
        $this->waiter('Ben')->forceFill(['is_login_rejected' => true])->save();
        $chie = $this->waiter('Chie');
        app(QuitGroup::class)($aki, $this->group);
        $this->assertSame(1, EventWaitingList::positionOf($this->event, $chie));

        app(SetParticipation::class)($this->first, $this->event, false);
        $this->assertSame(['Chie'], $this->in());
        $this->assertSame([], $this->newsOf($aki));

        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $aki->getKey()]);
        $this->assertSame(1, EventWaitingList::positionOf($this->event, $aki));
    }

    public function test_no_place_is_given_after_the_deadline_until_it_is_moved(): void
    {
        $this->waiter('Aki');
        $this->travel(7)->days();

        $this->actingAsAdmin()->delete('/admin/posts/participants/'.GroupEventMember::query()->sole()->id);
        $this->assertSame([], $this->in());
        $this->actingAs($this->member('Ben'))->post(route('group.events.waiting.store', $this->event))->assertSessionHas('error', 'The application deadline has passed.');

        $this->save(['application_deadline' => now()->addDay()->format('Y-m-d')]);
        $this->assertSame(['Aki'], $this->in());
    }

    public function test_waiting_where_a_place_is_free_joins_and_who_is_in_stays_in(): void
    {
        $this->event->update(['capacity' => 2]);
        $aki = $this->member('Aki');

        foreach (range(1, 2) as $press) {
            $this->actingAs($aki)->post(route('group.events.waiting.store', $this->event))->assertSessionHas('status', 'You are taking part in this event.');
        }
        $this->assertSame(['Fay', 'Aki'], $this->in());
        $this->assertSame(0, GroupEventWait::query()->count());
        $this->assertSame([], $this->newsOf($aki));
    }

    public function test_joining_a_place_nobody_could_take_ends_the_waiting(): void
    {
        $aki = $this->waiter('Aki');
        app(QuitGroup::class)($aki, $this->group);
        app(SetParticipation::class)($this->first, $this->event, false);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $aki->getKey()]);

        $this->actingAs($aki)->post(route('group.events.participation.store', $this->event));

        $this->assertSame(['Aki'], $this->in());
        $this->assertSame(0, GroupEventWait::query()->count());
    }

    public function test_a_newcomer_does_not_take_a_place_before_one_who_is_back_in_turn(): void
    {
        $aki = $this->waiter('Aki');
        app(QuitGroup::class)($aki, $this->group);
        app(SetParticipation::class)($this->first, $this->event, false);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $aki->getKey()]);

        $this->actingAs($this->member('Ben'))->post(route('group.events.participation.store', $this->event))->assertSessionHas('error', 'This event is full.');

        $this->assertSame(['Aki'], $this->in());
    }

    public function test_one_who_is_back_in_turn_joins_by_the_button_with_a_comment_on_classic(): void
    {
        $aki = $this->waiter('Aki');
        app(QuitGroup::class)($aki, $this->group);
        app(SetParticipation::class)($this->first, $this->event, false);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $aki->getKey()]);

        $this->actingAs($aki)->post(route('group.events.comment.store', $this->event), ['body' => 'I come!', 'participate' => '1'])->assertSessionHas('status', 'You joined the event.');

        $this->assertSame(['Aki'], $this->in());
    }

    /** As the withdrawal of a participant, which does not wait for the event's lock, ends in the middle of the press. */
    public function test_a_place_that_came_free_while_the_first_went_on_the_list_is_theirs(): void
    {
        $aki = $this->member('Aki');
        GroupEventWait::created(function (): void {
            GroupEventMember::query()->where('group_event_id', $this->event->getKey())->delete();
        });

        $this->assertTrue(app(SetWaiting::class)($aki, $this->event, true));

        $this->assertSame(['Aki'], $this->in());
    }

    public function test_one_who_joined_on_a_release_without_the_list_can_cancel(): void
    {
        GroupEventWait::query()->create(['group_event_id' => $this->event->getKey(), 'member_id' => $this->first->getKey()]);
        $this->waiter('Aki');

        app(SetParticipation::class)($this->first, $this->event, false);

        $this->assertSame(['Aki'], $this->in());
    }

    /** A site that went back to a release without the list, and on again. */
    public function test_one_who_is_in_already_gets_no_second_place(): void
    {
        $this->waiter('Aki');
        GroupEventWait::query()->create(['group_event_id' => $this->event->getKey(), 'member_id' => $this->first->getKey()]);

        $this->save(['capacity' => 3]);

        $this->assertSame(['Fay', 'Aki'], $this->in());
    }

    public function test_no_place_is_given_while_events_are_switched_off(): void
    {
        $this->waiter('Aki');
        $this->setSnsSetting(Feature::GroupEvent->settingKey(), false);

        app(WithdrawMember::class)($this->first);

        $this->assertSame([], $this->in());
    }

    public function test_an_organizer_who_does_without_the_list_turns_newcomers_away_and_keeps_who_waits(): void
    {
        $this->event->update(['accepts_waiting' => false]);
        $ben = $this->member('Ben');
        $this->actingAs($ben)->post("/events/{$this->event->getKey()}/waiting")->assertSessionHas('error', __('This event is full.'));
        $this->assertDatabaseCount('group_event_waits', 0);
        config(['openpne.surface_mode' => 'classic_default']);
        $this->get("/events/{$this->event->getKey()}")->assertOk()->assertDontSee('Join the waiting list');

        $this->event->update(['accepts_waiting' => true]);
        $amy = $this->waiter('Amy');
        $this->event->update(['accepts_waiting' => false]);
        $this->assertFalse(app(SetWaiting::class)($amy, $this->event, true));
        $this->actingAs($amy)->get("/events/{$this->event->getKey()}")->assertSee('Leave the waiting list');

        app(SetParticipation::class)($this->first, $this->event, false);
        $this->assertSame(['Amy'], $this->in());

        // A place that is free is still joined this way.
        app(SetParticipation::class)($amy, $this->event, false);
        $this->assertTrue(app(SetWaiting::class)($ben, $this->event, true));
    }

    public function test_the_form_turns_the_list_off_and_an_edit_without_the_field_keeps_it_off(): void
    {
        $form = ['name' => 'Meetup', 'body' => 'x', 'open_date' => now()->addDays(10)->toDateString(), 'area' => 'Library', 'capacity' => 1];
        $save = function (array $more) use ($form): bool {
            $this->actingAs($this->organizer)->post("/events/{$this->event->getKey()}/edit", [...$form, ...$more])->assertSessionHasNoErrors()->assertRedirect();

            return $this->event->refresh()->accepts_waiting;
        };

        $this->assertTrue($save([]));
        $this->assertFalse($save(['accepts_waiting' => '0']));
        $this->assertFalse($save([]));
        $this->get("/events/{$this->event->getKey()}/edit")->assertInertia(fn ($page) => $page->where('event.acceptsWaiting', false));
        $this->assertTrue($save(['accepts_waiting' => '1']));

        $this->post("/groups/{$this->group->getKey()}/events", $form)->assertSessionHasNoErrors();
        $this->assertTrue(GroupEvent::latest('id')->firstOrFail()->accepts_waiting);
    }

    public function test_only_members_of_the_group_wait(): void
    {
        $this->actingAs(Member::factory()->create())->post(route('group.events.waiting.store', $this->event))->assertNotFound();
        $this->assertSame(0, GroupEventWait::query()->count());
    }

    public function test_classic_offers_the_list_and_names_who_waits(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->waiter('Aki');
        $ben = $this->member('Ben');

        $this->actingAs($ben)->get(route('group.events.show', $this->event))->assertOk()
            ->assertSee('Join the waiting list')->assertDontSee('Participate in this event');
        $this->post(route('group.events.waiting.store', $this->event));
        $this->get(route('group.events.show', $this->event))->assertSee('You are number 2 on the waiting list.')->assertSee('Leave the waiting list');
        $this->get(route('group.events.member_list', $this->event))->assertSeeInOrder(['Fay', 'Waiting list', 'Aki', 'Ben']);
        $this->actingAs($this->first)->get(route('group.events.show', $this->event))->assertDontSee('Join the waiting list');
    }
}
