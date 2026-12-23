<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupTopic\TopicReadAccess;
use App\Filament\Resources\GroupEvents\Pages\ViewGroupEvent;
use App\Filament\Resources\GroupEvents\RelationManagers\EventMembersRelationManager;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\GroupEvent\EventParticipationNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

class EventParticipationNoticeTest extends TestCase
{
    use FakesWebPushTransport;
    use RefreshDatabase;

    private const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/device';

    private Group $group;

    private Member $organizer;

    private GroupEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default']);
        app()->setLocale('en');

        $this->group = Group::factory()->create(['name' => 'Book club', 'topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->organizer = $this->member('Olga');
        $this->event = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->organizer->getKey(), 'name' => 'Meetup']);
    }

    private function member(string $name): Member
    {
        $member = Member::factory()->create(['name' => $name, 'locale' => 'en']);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    private function join(Member $member): void
    {
        app(SetParticipation::class)($member, $this->event, joining: true);
    }

    private function cancel(Member $member): void
    {
        app(SetParticipation::class)($member, $this->event, joining: false);
    }

    /** Classic's form: the comment flips the roster. */
    private function rsvpWithComment(Member $member): void
    {
        $this->actingAs($member)->post(route('group.events.comment.store', $this->event), ['body' => 'About my plans']);
    }

    private function block(Member $member): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $this->organizer->getKey(), 'blocked_id' => $member->getKey(), 'created_at' => now()]);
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

    public function test_the_organizer_is_told_who_joined_and_reading_the_event_spends_it(): void
    {
        $this->join($this->member('Aki'));
        $this->assertSame(['Aki joined your event in Book club.'], $this->news());

        $this->actingAs($this->organizer)->get(route('group.events.show', $this->event))->assertOk();
        $this->assertSame([], $this->news());

        $this->join($this->member('Ben'));
        $this->assertSame(['Ben joined your event in Book club.'], $this->news());
        $this->assertSame(1, $this->organizer->notifications()->count());
    }

    public function test_members_joining_one_after_another_share_one_row(): void
    {
        foreach (['Aki', 'Ben'] as $name) {
            $this->join($this->member($name));
        }
        $this->assertSame(['Ben and 1 other joined your event in Book club.'], $this->news());

        $this->join($this->member('Chie'));
        $this->assertSame(['Chie and 2 others joined your event in Book club.'], $this->news());
    }

    public function test_the_organizer_is_told_of_a_cancellation(): void
    {
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];
        $this->event->participants()->attach([$aki->getKey(), $ben->getKey()]);

        $this->cancel($aki);
        $this->assertSame(['Aki canceled their participation in your event in Book club.'], $this->news());

        $this->join($this->member('Chie'));
        $this->assertSame(['Participants of your event in Book club: 1 joined, 1 canceled.'], $this->news());
    }

    public function test_a_change_taken_back_before_it_was_read_leaves_no_news_of_it(): void
    {
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];
        $this->join($aki);
        $this->join($ben);

        $this->cancel($ben);
        $this->assertSame(['Aki joined your event in Book club.'], $this->news());

        $this->cancel($aki);
        $this->assertSame([], $this->news());
        $this->assertSame(0, $this->organizer->notifications()->count());
    }

    public function test_a_change_taken_back_before_the_worker_comes_leaves_nothing(): void
    {
        $this->subscribe();
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];
        $this->event->participants()->attach($ben);
        config(['queue.default' => 'database']);

        $this->join($aki);
        $this->cancel($aki);
        $this->cancel($ben);
        $this->join($ben);
        Artisan::call('queue:work', ['--stop-when-empty' => true]);

        $this->assertSame([], $this->news());
        $this->assertSame([], $this->pushesTo(self::ENDPOINT));
    }

    public function test_an_rsvp_with_a_comment_takes_the_member_out_of_the_row(): void
    {
        [$aki, $ben] = [$this->member('Aki'), $this->member('Ben')];
        $this->join($aki);
        $this->join($ben);

        $this->rsvpWithComment($aki);
        $this->assertFalse($this->event->isParticipant($aki));
        $this->assertEqualsCanonicalizing(['Aki commented on your event in Book club.', 'Ben joined your event in Book club.'], $this->news());

        $this->join($aki);
        $this->assertContains('Aki and 1 other joined your event in Book club.', $this->news());
    }

    public function test_an_administrators_removal_takes_the_member_out_of_the_row(): void
    {
        $this->join($this->member('Aki'));

        $this->actingAsAdmin();
        Livewire::test(EventMembersRelationManager::class, ['ownerRecord' => $this->event, 'pageClass' => ViewGroupEvent::class])
            ->callAction(TestAction::make('delete')->table(GroupEventMember::query()->sole()));

        $this->assertSame(0, $this->event->participantCount());
        $this->assertSame([], $this->news());
    }

    public function test_a_member_blocked_since_they_joined_drops_out_on_canceling(): void
    {
        $aki = $this->member('Aki');
        $this->join($aki);
        $this->block($aki);
        $this->cancel($aki);

        $this->assertSame([], $this->news());
    }

    public function test_a_second_press_tells_nothing_new(): void
    {
        $aki = $this->member('Aki');
        $this->join($aki);
        $row = $this->organizer->notifications()->sole();
        $this->join($aki);

        $this->assertTrue($this->organizer->notifications()->sole()->is($row));
    }

    public function test_an_rsvp_with_a_comment_is_told_by_the_comment_alone(): void
    {
        $aki = $this->member('Aki');
        $this->rsvpWithComment($aki);

        $this->assertTrue($this->event->isParticipant($aki));
        $this->assertSame(['Aki commented on your event in Book club.'], $this->news());
    }

    public function test_nobody_is_told_of_the_organizers_own_joining(): void
    {
        $this->join($this->organizer);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_block_an_organizer_who_left_and_a_withdrawn_organizer_get_nothing(): void
    {
        $aki = $this->member('Aki');
        $this->block($aki);
        $this->join($aki);
        $this->assertDatabaseCount('notifications', 0);

        GroupMember::query()->where('member_id', $this->organizer->getKey())->delete();
        $this->join($this->member('Ben'));
        $this->assertDatabaseCount('notifications', 0);

        $this->event->forceFill(['member_id' => null])->save();
        $this->event->refresh();
        $this->join($this->member('Chie'));
        $this->assertDatabaseCount('notifications', 0);
        $this->assertSame(3, $this->event->participantCount());
    }

    public function test_mail_is_off_until_the_organizer_asks_for_it(): void
    {
        Mail::fake();
        $notification = new EventParticipationNotification((int) $this->event->getKey(), (int) $this->member('Aki')->getKey(), joined: true);
        $this->assertSame([], $notification->via($this->organizer));

        $this->organizer->setNotificationSetting(NotificationKind::GroupEventParticipation, NotificationChannel::Mail, true);
        $this->assertSame(['mail'], $notification->via($this->organizer->fresh()));
        $this->assertTrue($notification->shouldSend($this->organizer, 'mail'));

        $this->setSnsSetting(Feature::GroupEvent->settingKey(), false);
        $this->assertFalse($notification->shouldSend($this->organizer, 'mail'));
    }

    public function test_the_screen_notice_can_be_switched_off(): void
    {
        $this->organizer->setNotificationSetting(NotificationKind::GroupEventParticipation, NotificationChannel::Web, false);
        $this->join($this->member('Aki'));

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_the_mail_says_which_way_it_went_and_how_many_there_are_now(): void
    {
        $aki = $this->member('Aki');
        $this->event->participants()->attach($aki);
        $body = fn (bool $joined, string $locale): string => (new EventParticipationNotification((int) $this->event->getKey(), (int) $aki->getKey(), $joined))
            ->locale($locale)->toMail($this->organizer)->viewData['body'];

        $this->assertStringContainsString("Aki joined your event \"Meetup\" in Book club.\n\nParticipants: 1", $body(true, 'en'));
        $this->assertStringContainsString('Aki canceled their participation in your event "Meetup" in Book club.', $body(false, 'en'));
        $this->assertStringContainsString("Akiさんが「Book club」のイベント「Meetup」に参加しました。\n\n参加人数: 1", $body(true, 'ja'));
        $this->assertStringContainsString('Akiさんが「Book club」のイベント「Meetup」への参加を取り消しました。', $body(false, 'ja'));
    }

    public function test_a_device_is_pushed_once_until_the_row_is_read(): void
    {
        $this->subscribe();

        $this->join($this->member('Aki'));
        $this->join($this->member('Ben'));
        $this->assertSame(['Aki joined your event in Book club.'], array_column($this->pushesTo(self::ENDPOINT), 'title'));

        $this->organizer->unreadNotifications()->update(['read_at' => now()]);
        $this->join($this->member('Chie'));
        $this->assertCount(2, $this->pushesTo(self::ENDPOINT));
    }
}
