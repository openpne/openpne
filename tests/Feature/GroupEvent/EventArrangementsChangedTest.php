<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\EventArrangements;
use App\Features\GroupEvent\Events\EventArrangementsChanged;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Notifications\NotificationPreview;
use App\Jobs\BroadcastEventArrangementsChanged;
use App\Mail\Template\MailTemplate;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\Member;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\ReadsBroadcasts;
use Tests\TestCase;

class EventArrangementsChangedTest extends TestCase
{
    use ReadsBroadcasts;
    use RefreshDatabase;

    private Group $group;

    private Member $author;

    private GroupEvent $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-05-01 12:00:00');
        $this->group = Group::factory()->create(['name' => 'Book club', 'topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->author = $this->member();
        $this->event = GroupEvent::factory()->create([
            'group_id' => $this->group->getKey(),
            'member_id' => $this->author->getKey(),
            'name' => 'Meetup',
            'open_date' => '2026-05-10',
            'open_date_comment' => '19:00-',
            'area' => 'Shibuya',
        ]);
    }

    private function member(): Member
    {
        $member = Member::factory()->create(['locale' => 'en']);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    private function participant(): Member
    {
        $member = $this->member();
        $this->event->participants()->attach($member);

        return $member;
    }

    /** @param array<string, mixed> $changes */
    private function save(array $changes, ?Member $editor = null): void
    {
        $event = $this->event->fresh();

        $this->actingAs($editor ?? $this->author)->post("/events/{$event->getKey()}/edit", [
            'name' => $event->name,
            'body' => $event->body,
            'open_date' => $event->open_date->format('Y-m-d'),
            'open_date_comment' => $event->open_date_comment,
            'area' => $event->area,
            ...$changes,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    /** @param array<string, string> $changes */
    #[DataProvider('changes')]
    public function test_a_changed_date_or_place_reaches_the_participants_only(array $changes, string $reason): void
    {
        Notification::fake();
        $participant = $this->participant();
        $bystander = $this->member();

        $this->save($changes);

        $this->assertSame(['mail', 'database'], $this->channelsTold($participant, EventArrangementsChangedNotification::class));
        $this->assertSame($reason, $participant->notifications()->sole()->data['reason']);
        $this->assertSame([], $this->channelsTold($bystander, EventArrangementsChangedNotification::class));
        $this->assertSame([], $this->channelsTold($this->author, EventArrangementsChangedNotification::class));
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function changes(): array
    {
        return [
            'the day' => [['open_date' => '2026-05-11'], 'date'],
            'the time, written beside the day' => [['open_date_comment' => '20:00-'], 'date'],
            'the start time' => [['open_time' => '19:30'], 'date'],
            'the place' => [['area' => 'Ueno'], 'place'],
            'both' => [['open_date' => '2026-05-11', 'area' => 'Ueno'], 'date_and_place'],
        ];
    }

    public function test_the_start_time_stands_between_the_day_and_the_note(): void
    {
        $this->event->update(['open_time' => '19:00', 'open_date_comment' => 'Bring a book']);

        $this->assertSame('May 10, 2026 19:00 Bring a book', EventArrangements::of($this->event->fresh())->dateLine('en'));
    }

    public function test_a_change_queued_by_a_release_without_the_start_time_is_still_delivered(): void
    {
        $queued = str_replace(
            ['O:'.strlen(EventArrangements::class).':"'.EventArrangements::class.'":4:', 's:8:"openTime";N;'],
            ['O:'.strlen(EventArrangements::class).':"'.EventArrangements::class.'":3:', ''],
            serialize(EventArrangements::of($this->event)),
        );
        $this->assertStringNotContainsString('openTime', $queued);
        $previous = unserialize($queued);

        $this->assertNull($previous->changeTo(EventArrangements::of($this->event)));
        $this->assertSame('May 10, 2026 19:00-', $previous->dateLine('en'));
        $this->event->update(['open_time' => '19:00']);
        $this->assertSame('date', $previous->changeTo(EventArrangements::of($this->event->fresh()))?->value);
    }

    public function test_any_other_edit_tells_nobody(): void
    {
        Notification::fake();
        $this->participant();

        $this->save([
            'name' => 'Big meetup',
            'body' => 'New text',
            'application_deadline' => '2026-05-09',
            'capacity' => '5',
            'area' => '  Shibuya ',
        ]);

        $this->assertSame('Big meetup', $this->event->fresh()->name);
        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_the_same_save_sent_twice_tells_once(): void
    {
        Notification::fake();
        $participant = $this->participant();

        $this->save(['area' => 'Ueno']);
        $this->save(['area' => 'Ueno']);

        $this->assertSame(['mail', 'database'], $this->channelsTold($participant, EventArrangementsChangedNotification::class));
    }

    public function test_correcting_an_event_that_is_over_tells_nobody_but_moving_it_ahead_does(): void
    {
        Notification::fake();
        $participant = $this->participant();
        $this->travelTo('2026-05-20 12:00:00');

        $this->save(['area' => 'Ueno', 'open_date' => '2026-05-09']);
        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);

        $this->save(['open_date' => '2026-05-30']);
        $this->assertNotSame([], $this->channelsTold($participant, EventArrangementsChangedNotification::class));
    }

    public function test_a_participant_who_left_the_members_only_group_or_may_not_log_in_is_not_told(): void
    {
        Notification::fake();
        $left = $this->participant();
        GroupMember::where('member_id', $left->getKey())->delete();
        $rejected = $this->participant();
        $rejected->forceFill(['is_login_rejected' => true])->save();

        $this->save(['area' => 'Ueno']);
        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);

        $this->group->update(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->save(['area' => 'Ikebukuro']);
        $this->assertNotSame([], $this->channelsTold($left, EventArrangementsChangedNotification::class));
        $this->assertSame([], $this->channelsTold($rejected, EventArrangementsChangedNotification::class));
    }

    public function test_an_editor_who_joined_their_own_event_is_not_told(): void
    {
        Notification::fake();
        $this->event->participants()->attach($this->author);

        $this->save(['area' => 'Ueno']);

        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_a_block_keeps_the_notice_and_hides_the_editor(): void
    {
        $participant = $this->participant();
        $blocking = $this->participant();
        DB::table('member_blocks')->insert(['blocker_id' => $blocking->getKey(), 'blocked_id' => $this->author->getKey(), 'created_at' => now()]);

        $this->save(['area' => 'Ueno']);

        $this->assertSame($this->author->getKey(), $participant->notifications()->sole()->data['editor_id']);
        $this->assertNull($blocking->notifications()->sole()->data['editor_id']);
    }

    public function test_a_member_can_turn_either_channel_off(): void
    {
        Notification::fake();
        $noMail = $this->participant();
        $noMail->setNotificationSetting(NotificationKind::GroupEventArrangementsChanged, NotificationChannel::Mail, false);
        $neither = $this->participant();
        $neither->setNotificationSetting(NotificationKind::GroupEventArrangementsChanged, NotificationChannel::Mail, false);
        $neither->setNotificationSetting(NotificationKind::GroupEventArrangementsChanged, NotificationChannel::Web, false);

        $this->save(['area' => 'Ueno']);

        $this->assertSame(['database'], $this->channelsTold($noMail, EventArrangementsChangedNotification::class));
        $this->assertSame([], $this->channelsTold($neither, EventArrangementsChangedNotification::class));
    }

    public function test_an_administrator_can_turn_the_mail_off(): void
    {
        Notification::fake();
        $participant = $this->participant();
        DB::table('mail_templates')->insert(['key' => MailTemplate::GroupEventArrangementsChanged->value, 'is_enabled' => false]);

        $this->save(['area' => 'Ueno']);

        $this->assertSame(['database'], $this->channelsTold($participant, EventArrangementsChangedNotification::class));
    }

    public function test_the_mail_says_what_it_was_and_what_it_is(): void
    {
        $participant = $this->participant();
        $previous = EventArrangements::of($this->event);
        $this->event->update(['open_date' => '2026-05-11', 'open_date_comment' => '20:00-', 'area' => 'Ueno']);
        $notification = new EventArrangementsChangedNotification($this->event->fresh(), (int) $this->author->getKey(), $previous, ['mail']);

        $body = (string) $notification->locale('ja')->toMail($participant)->viewData['body'];

        $this->assertStringContainsString("開催日: 2026年05月11日 20:00-\n場所: Ueno\n", $body);
        $this->assertStringContainsString("変更前\n開催日: 2026年05月10日 19:00-\n場所: Shibuya\n", $body);
        $this->assertStringContainsString("/events/{$this->event->getKey()}", $body);
    }

    public function test_a_queued_notice_is_decided_again_when_it_is_delivered(): void
    {
        $participant = $this->participant();
        $previous = EventArrangements::of($this->event);
        $sends = fn (): bool => (new EventArrangementsChangedNotification($this->event->fresh(), (int) $this->author->getKey(), $previous, ['mail']))
            ->shouldSend($participant, 'mail');

        $this->assertFalse($sends(), 'the change has been put back');

        $this->event->update(['area' => 'Ueno']);
        $this->assertTrue($sends());

        $this->event->participants()->detach($participant);
        $this->assertFalse($sends(), 'the member has cancelled');
    }

    public function test_the_feed_row_says_what_changed_and_quotes_the_new_date_and_place(): void
    {
        $participant = $this->participant();

        $this->save(['open_date' => '2026-05-11', 'area' => 'Ueno']);

        $this->actingAs($participant)->get('/notifications')
            ->assertOk()
            ->assertSee('The date and place of an event you joined in Book club have changed.')
            ->assertSee('May 11, 2026 19:00-')
            ->assertSee('Ueno');
    }

    public function test_a_long_title_or_note_does_not_push_out_what_changed(): void
    {
        $participant = $this->participant();
        $this->event->update(['name' => str_repeat('長', 60), 'open_date_comment' => str_repeat('補', 100)]);

        $this->save(['area' => '上野公園']);
        $this->save(['area' => '代々木公園', 'open_date' => '2026-05-11']);

        [$both, $place] = $participant->notifications()->get()->sortByDesc(fn ($row) => $row->data['reason'] === 'date_and_place')->values()
            ->map(fn ($row): array => explode("\n", (string) NotificationPreview::for($row->data, $participant)->excerpt()));
        $this->assertCount(3, $both);
        $this->assertSame('代々木公園', $both[2]);
        $this->assertSame('代々木公園', $place[1]);
        $this->assertLessThanOrEqual(28, max(mb_strwidth($both[0]), mb_strwidth($both[1]), mb_strwidth($place[0])));
    }

    public function test_a_place_holding_a_long_run_of_spaces_can_still_be_edited(): void
    {
        $this->event->update(['area' => 'a'.str_repeat(' ', 20000).'b', 'open_date_comment' => str_repeat(' ', 20000).'x']);

        $this->save(['area' => 'Ueno', 'open_date_comment' => '19:00-']);

        $this->assertSame('Ueno', $this->event->fresh()->area);
    }

    public function test_a_member_who_joined_after_the_change_is_not_told(): void
    {
        Queue::fake([BroadcastEventArrangementsChanged::class]);
        $before = $this->participant();
        $this->save(['area' => 'Ueno']);
        $job = Queue::pushed(BroadcastEventArrangementsChanged::class)->sole();
        $this->travel(5)->seconds();
        $after = $this->participant();

        Notification::fake();
        app()->call([$job, 'handle']);

        $this->assertNotSame([], $this->channelsTold($before, EventArrangementsChangedNotification::class));
        $this->assertSame([], $this->channelsTold($after, EventArrangementsChangedNotification::class));
    }

    public function test_a_notice_that_cannot_be_sent_leaves_the_rest_of_the_save_done(): void
    {
        $file = File::factory()->create();
        $image = $this->event->images()->create(['file_id' => $file->getKey(), 'number' => 1]);
        Event::listen(EventArrangementsChanged::class, fn () => throw new RuntimeException('mail server down'));

        $this->actingAs($this->author)->post("/events/{$this->event->getKey()}/edit", [
            'name' => 'Meetup', 'body' => 'x', 'open_date' => '2026-05-10', 'area' => 'Ueno', 'remove_images' => [$image->getKey()],
        ])->assertServerError();

        $this->assertSame('Ueno', $this->event->fresh()->area);
        $this->assertModelMissing($file);
    }
}
