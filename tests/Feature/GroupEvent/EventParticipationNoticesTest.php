<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Models\Member;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesWebPushTransport;

/** The organizer is told who joined and who cancelled, in one row that is kept up to date until it is read. */
class EventParticipationNoticesTest extends GroupEventTestCase
{
    use FakesWebPushTransport;

    private const string ENDPOINT = 'https://fcm.googleapis.com/fcm/send/device';

    private Member $organizer;

    private GroupEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->modern();
        app()->setLocale('en');
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->organizer = $this->named('Olga');
        $this->event = $this->event(['member_id' => $this->organizer->getKey(), 'name' => 'Meetup']);
    }

    private function named(string $name): Member
    {
        return $this->joined(attributes: ['name' => $name, 'locale' => 'en']);
    }

    private function join(Member $member): void
    {
        app(SetParticipation::class)($member, $this->event, joining: true);
    }

    private function cancel(Member $member): void
    {
        app(SetParticipation::class)($member, $this->event, joining: false);
    }

    /** Classic's form: the comment turns the roster. */
    private function rsvpWithComment(Member $member): void
    {
        $this->actingAs($member)->post(route('group.events.comment.store', $this->event), ['body' => 'About my plans'])->assertSessionHas('status');
    }

    private function subscribe(): void
    {
        $this->configureVapid();
        $this->fakeWebPushTransport();
        $this->organizer->updatePushSubscription(self::ENDPOINT, 'key', 'token', 'aes128gcm');
    }

    /** @return list<string> the unread sentences of the organizer's feed, newest first */
    private function news(): array
    {
        $rows = $this->actingAs($this->organizer)->get('/notifications')->viewData('page')['props']['feed']['data'];

        return array_column(array_filter($rows, static fn (array $row): bool => ! $row['read']), 'label');
    }

    public function test_the_row_gathers_who_joined_until_the_event_is_read(): void
    {
        $this->join($aki = $this->named('Aki'));
        $this->assertSame(['Aki joined your event in Hikers.'], $this->news());
        $row = $this->organizer->notifications()->sole();
        $this->join($aki); // A second press tells nothing new.
        $this->assertTrue($this->organizer->notifications()->sole()->is($row));

        $this->join($this->named('Ben'));
        $this->assertSame(['Ben and 1 other joined your event in Hikers.'], $this->news());
        $this->join($this->named('Chie'));
        $this->assertSame(['Chie and 2 others joined your event in Hikers.'], $this->news());

        $this->get(route('group.events.show', $this->event))->assertOk();
        $this->assertSame([], $this->news());
        $this->join($this->named('Dai'));
        $this->assertSame(['Dai joined your event in Hikers.'], $this->news());
        $this->assertSame(1, $this->organizer->notifications()->count());
    }

    public function test_cancellations_are_told_and_counted_beside_the_joins(): void
    {
        $this->event->participants()->attach($aki = $this->named('Aki'));

        $this->cancel($aki);
        $this->assertSame(['Aki canceled their participation in your event in Hikers.'], $this->news());
        $this->join($this->named('Chie'));
        $this->assertSame(['Participants of your event in Hikers: 1 joined, 1 canceled.'], $this->news());
    }

    public function test_a_change_taken_back_before_it_was_read_leaves_no_news_of_it(): void
    {
        [$aki, $ben] = [$this->named('Aki'), $this->named('Ben')];
        $this->join($aki);
        $this->join($ben);

        $this->cancel($ben);
        $this->assertSame(['Aki joined your event in Hikers.'], $this->news());

        $this->block($this->organizer, $aki); // Blocked since they joined: drops out just the same.
        $this->cancel($aki);
        $this->assertSame([], $this->news());
        $this->assertSame(0, $this->organizer->notifications()->count());
    }

    public function test_a_change_taken_back_before_the_worker_comes_pushes_nothing(): void
    {
        $this->subscribe();
        [$aki, $ben] = [$this->named('Aki'), $this->named('Ben')];
        $this->event->participants()->attach($ben);
        config(['queue.default' => 'database']);

        $this->join($aki);
        $this->cancel($aki);
        $this->cancel($ben);
        $this->join($ben);
        // Job by job and not by queue:work, which sleeps before it finds the queue empty.
        $ran = 0;
        while (($job = Queue::connection('database')->pop()) !== null) {
            $job->fire();
            $ran++;
        }

        $this->assertGreaterThan(0, $ran);
        $this->assertSame([], $this->news());
        $this->assertSame([], $this->pushesTo(self::ENDPOINT));
    }

    public function test_a_change_made_with_a_comment_is_told_by_the_comment_alone(): void
    {
        [$aki, $ben, $chie] = [$this->named('Aki'), $this->named('Ben'), $this->named('Chie')];
        $this->join($aki);
        $this->join($ben);

        $this->rsvpWithComment($aki);
        $this->assertFalse($this->event->isParticipant($aki));
        $this->rsvpWithComment($chie);
        $this->assertTrue($this->event->isParticipant($chie));
        $this->assertEqualsCanonicalizing(
            ['Aki commented on your event in Hikers.', 'Chie commented on your event in Hikers.', 'Ben joined your event in Hikers.'],
            $this->news(),
        );

        $this->join($aki);
        $this->assertContains('Aki and 1 other joined your event in Hikers.', $this->news());
    }

    public function test_a_button_that_changes_nothing_leaves_the_news(): void
    {
        $this->join($member = $this->named('Aki'));

        // From a page opened before the joining.
        $this->actingAs($member)->post(route('group.events.comment.store', $this->event), ['body' => 'See you', 'participate' => 'x'])->assertSessionHas('status', 'You joined the event.');

        $this->assertContains('Aki joined your event in Hikers.', $this->news());
    }

    public function test_an_administrators_removal_takes_the_member_out_of_the_row(): void
    {
        $this->join($this->named('Aki'));

        $this->actingAsAdmin();
        $this->delete('/admin/posts/participants/'.GroupEventMember::query()->sole()->id);

        $this->assertSame(0, $this->event->participantCount());
        $this->assertSame([], $this->news());
    }

    public function test_who_is_told_nothing(): void
    {
        $this->join($this->organizer);
        $this->assertDatabaseCount('notifications', 0);

        $this->block($this->organizer, $aki = $this->named('Aki'));
        $this->join($aki);
        $this->assertDatabaseCount('notifications', 0);

        $this->organizer->setNotificationSetting(NotificationKind::GroupEventParticipation, NotificationChannel::Web, false);
        $this->join($this->named('Ben'));
        $this->assertDatabaseCount('notifications', 0);
        $this->organizer->setNotificationSetting(NotificationKind::GroupEventParticipation, NotificationChannel::Web, true);

        $this->leave($this->organizer);
        $this->join($this->named('Chie'));
        $this->assertDatabaseCount('notifications', 0);

        $this->event->forceFill(['member_id' => null])->save();
        $this->event->refresh();
        $this->join($this->named('Dai'));
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame(5, $this->event->participantCount());
    }

    public function test_mail_is_off_until_the_organizer_asks_for_it(): void
    {
        $notification = new EventParticipationNotification((int) $this->event->getKey(), (int) $this->named('Aki')->getKey(), joined: true);
        $this->assertSame([], $notification->via($this->organizer));

        $this->organizer->setNotificationSetting(NotificationKind::GroupEventParticipation, NotificationChannel::Mail, true);
        $this->assertSame(['mail'], $notification->via($this->organizer->fresh()));
        $this->assertTrue($notification->shouldSend($this->organizer, 'mail'));

        $this->setSnsSetting(Feature::GroupEvent->settingKey(), false);
        $this->assertFalse($notification->shouldSend($this->organizer, 'mail'));
    }

    public function test_the_mail_says_which_way_it_went_and_how_many_there_are_now(): void
    {
        $this->event->participants()->attach($aki = $this->named('Aki'));
        $body = fn (bool $joined, string $locale): string => (new EventParticipationNotification((int) $this->event->getKey(), (int) $aki->getKey(), $joined))
            ->locale($locale)->toMail($this->organizer)->viewData['body'];

        $this->assertStringContainsString("Aki joined your event \"Meetup\" in Hikers.\n\nParticipants: 1", $body(true, 'en'));
        $this->assertStringContainsString('Aki canceled their participation in your event "Meetup" in Hikers.', $body(false, 'en'));
        $this->assertStringContainsString("Akiさんが「Hikers」のイベント「Meetup」に参加しました。\n\n参加人数: 1", $body(true, 'ja'));
        $this->assertStringContainsString('Akiさんが「Hikers」のイベント「Meetup」への参加を取り消しました。', $body(false, 'ja'));
    }

    public function test_a_device_is_pushed_once_until_the_row_is_read(): void
    {
        $this->subscribe();

        $this->join($this->named('Aki'));
        $this->join($this->named('Ben'));
        $this->assertSame(['Aki joined your event in Hikers.'], array_column($this->pushesTo(self::ENDPOINT), 'title'));

        $this->organizer->unreadNotifications()->update(['read_at' => now()]);
        $this->join($this->named('Chie'));
        $this->assertCount(2, $this->pushesTo(self::ENDPOINT));
    }
}
