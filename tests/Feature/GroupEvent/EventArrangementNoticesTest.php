<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\EventArrangements;
use App\Features\GroupEvent\Events\EventArrangementsChanged;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Notifications\NotificationPreview;
use App\Files\ImageEdit;
use App\Jobs\BroadcastEventArrangementsChanged;
use App\Mail\Template\MailTemplate;
use App\Models\File;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Notifications\GroupEvent\EventArrangementsChangedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\ReadsBroadcasts;

/** The participants are told of a new date or place. */
class EventArrangementNoticesTest extends GroupEventTestCase
{
    use ReadsBroadcasts;

    private Member $author;

    private GroupEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->author = $this->joined();
        $this->event = $this->event(['member_id' => $this->author->getKey(), 'name' => 'Meetup', 'open_date' => '2026-10-20', 'open_date_comment' => '19:00-', 'area' => 'Shibuya']);
    }

    private function participant(): Member
    {
        $this->event->participants()->attach($member = $this->joined(attributes: ['locale' => 'en']));

        return $member;
    }

    private function save(mixed ...$changes): void
    {
        $event = $this->event->fresh();
        app(UpdateEvent::class)($this->author, $event, $this->data($event, ...$changes), ImageEdit::none());
    }

    /** @return list<string> */
    private function told(Member $member): array
    {
        return $this->channelsTold($member, EventArrangementsChangedNotification::class);
    }

    private function assertNobodyTold(): void
    {
        Notification::assertNothingSent();
        $this->assertDatabaseCount('notifications', 0);
    }

    /** @param  array<string, string>  $changes */
    #[DataProvider('changes')]
    public function test_a_changed_date_or_place_reaches_the_participants_only(array $changes, string $reason): void
    {
        Notification::fake();
        [$participant, $bystander] = [$this->participant(), $this->joined()];
        $this->event->participants()->attach($this->author);

        $this->save(...$changes);
        $this->save(...$changes); // The same save sent twice tells once.

        $this->assertSame(['mail', 'database'], $this->told($participant));
        $this->assertSame($reason, $participant->notifications()->sole()->data['reason']);
        $this->assertSame([[], []], [$this->told($bystander), $this->told($this->author)]);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function changes(): array
    {
        return [
            'the day' => [['open_date' => '2026-10-21'], 'date'],
            'the time, written beside the day' => [['open_date_comment' => '20:00-'], 'date'],
            'the start time' => [['open_time' => '19:30'], 'date'],
            'the place' => [['area' => 'Ueno'], 'place'],
            'both' => [['open_date' => '2026-10-21', 'area' => 'Ueno'], 'date_and_place'],
        ];
    }

    public function test_any_other_edit_tells_nobody(): void
    {
        Notification::fake();
        $this->participant();

        // By the form, which takes the spaces off.
        $this->actingAs($this->author)->post(route('group.events.update', $this->event), $this->form([
            'name' => 'Big meetup', 'open_date' => '2026-10-20', 'open_date_comment' => '19:00-', 'area' => 'Shibuya ', 'application_deadline' => '2026-10-19', 'capacity' => '5',
        ]))->assertSessionHasNoErrors();

        $this->assertSame('Big meetup', $this->event->fresh()->name);
        $this->assertNobodyTold();
    }

    public function test_correcting_an_event_that_is_over_tells_nobody_but_moving_it_ahead_does(): void
    {
        Notification::fake();
        $participant = $this->participant();
        $this->travelTo('2026-10-30 12:00:00');

        $this->save(area: 'Ueno', open_date: '2026-10-19');
        $this->assertNobodyTold();

        $this->save(open_date: '2026-11-09');
        $this->assertNotSame([], $this->told($participant));
    }

    public function test_a_participant_who_may_not_read_the_event_or_not_log_in_is_not_told(): void
    {
        Notification::fake();
        [$left, $rejected] = [$this->participant(), $this->participant()];
        $this->leave($left);
        $rejected->forceFill(['is_login_rejected' => true])->save();

        $this->save(area: 'Ueno');
        $this->assertNobodyTold();

        $this->group->update(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->save(area: 'Ikebukuro');
        $this->assertNotSame([], $this->told($left));
        $this->assertSame([], $this->told($rejected));
    }

    public function test_a_member_can_turn_either_channel_off(): void
    {
        Notification::fake();
        [$noMail, $neither, $both] = [$this->participant(), $this->participant(), $this->participant()];
        $noMail->setNotificationSetting(NotificationKind::GroupEventArrangementsChanged, NotificationChannel::Mail, false);
        $neither->setNotificationSetting(NotificationKind::GroupEventArrangementsChanged, NotificationChannel::Mail, false);
        $neither->setNotificationSetting(NotificationKind::GroupEventArrangementsChanged, NotificationChannel::Web, false);

        $this->save(area: 'Ueno');
        $this->assertSame([['database'], [], ['mail', 'database']], [$this->told($noMail), $this->told($neither), $this->told($both)]);
    }

    public function test_an_administrator_can_turn_the_mail_off(): void
    {
        Notification::fake();
        DB::table('mail_templates')->insert(['key' => MailTemplate::GroupEventArrangementsChanged->value, 'is_enabled' => false]);
        $participant = $this->participant();

        $this->save(area: 'Ueno');

        $this->assertSame(['database'], $this->told($participant));
    }

    public function test_the_worker_tells_who_had_joined_by_then_and_only_of_a_change_that_stands(): void
    {
        Queue::fake([BroadcastEventArrangementsChanged::class]);
        $before = $this->participant();
        $this->save(area: 'Ueno');
        $job = Queue::pushed(BroadcastEventArrangementsChanged::class)->sole();
        $this->travel(5)->seconds();
        $after = $this->participant();

        Notification::fake();
        // Put back before the worker comes, there is no change to tell.
        $this->event->refresh()->update(['area' => 'Shibuya']);
        app()->call([$job, 'handle']);
        $this->assertNobodyTold();

        $this->event->update(['area' => 'Ueno']);
        app()->call([$job, 'handle']);

        $this->assertNotSame([], $this->told($before));
        $this->assertSame([], $this->told($after));
    }

    public function test_a_queued_mail_is_decided_again_when_it_is_delivered(): void
    {
        $participant = $this->participant();
        $previous = EventArrangements::of($this->event);
        $sends = fn (): bool => (new EventArrangementsChangedNotification($this->event->fresh(), (int) $this->author->getKey(), $previous, ['mail']))->shouldSend($participant, 'mail');

        $this->assertFalse($sends(), 'the change has been put back');
        $this->event->update(['area' => 'Ueno']);
        $this->assertTrue($sends());
        $this->event->participants()->detach($participant);
        $this->assertFalse($sends(), 'the member has cancelled');
    }

    public function test_the_mail_says_what_it_was_and_what_it_is(): void
    {
        $previous = EventArrangements::of($this->event);
        $this->event->update(['open_date' => '2026-10-21', 'open_date_comment' => '20:00-', 'area' => 'Ueno']);

        $body = (string) (new EventArrangementsChangedNotification($this->event->fresh(), (int) $this->author->getKey(), $previous, ['mail']))
            ->locale('ja')->toMail($this->participant())->viewData['body'];

        $this->assertStringContainsString("開催日: 2026年10月21日 20:00-\n場所: Ueno\n", $body);
        $this->assertStringContainsString("変更前\n開催日: 2026年10月20日 19:00-\n場所: Shibuya\n", $body);
        $this->assertStringContainsString("/events/{$this->event->getKey()}", $body);
    }

    public function test_a_place_decided_later_or_taken_back_is_told_as_open(): void
    {
        $participant = $this->participant();
        $mail = function (string $from, string $to) use ($participant): string {
            $this->event->update(['area' => $from]);
            $previous = EventArrangements::of($this->event);
            $this->event->update(['area' => $to]);

            return (string) (new EventArrangementsChangedNotification($this->event->fresh(), (int) $this->author->getKey(), $previous, ['mail']))
                ->locale('ja')->toMail($participant)->viewData['body'];
        };

        $decided = $mail('', 'Ueno');
        $this->assertStringContainsString("場所: Ueno\n\n変更前\n", $decided);
        $this->assertStringContainsString("場所: 未定\n\nhttp", $decided);
        $this->assertStringContainsString("場所: 未定\n\n変更前\n", $mail('Ueno', ''));
        $this->assertStringContainsString("場所: 0\n\n変更前\n", $mail('Ueno', '0'));

        app()->setLocale('en');
        foreach (['2026-10-20', '2026-10-24'] as $date) {
            $participant->notifications()->delete();
            $this->event->refresh()->update(['area' => 'Ueno']);
            $this->save(open_date: $date, area: '');
            $this->assertStringEndsWith("\nNo place is set.", (string) NotificationPreview::for($participant->notifications()->sole()->data, $participant)->excerpt());
        }

        $this->event->update(['area' => '']);
        $previous = EventArrangements::of($this->event);
        $this->event->update(['open_date' => '2026-10-22']);
        $this->assertStringNotContainsString('場所:', (string) (new EventArrangementsChangedNotification($this->event->fresh(), (int) $this->author->getKey(), $previous, ['mail']))
            ->locale('ja')->toMail($participant)->viewData['body']);
    }

    public function test_the_feed_row_says_what_changed_and_leaves_the_editor_out_for_who_blocks_them(): void
    {
        [$participant, $blocking] = [$this->participant(), $this->participant()];
        $this->block($blocking, $this->author);

        $this->save(open_date: '2026-10-21', area: 'Ueno');

        $this->assertSame($this->author->getKey(), $participant->notifications()->sole()->data['editor_id']);
        $this->assertNull($blocking->notifications()->sole()->data['editor_id']);
        $this->actingAs($participant)->get('/notifications')->assertOk()
            ->assertSee('The date and place of an event you joined in Hikers have changed.')
            ->assertSee('October 21, 2026 19:00-')
            ->assertSee('Ueno');
    }

    public function test_a_long_title_or_note_does_not_push_out_what_changed(): void
    {
        $participant = $this->participant();
        $this->event->update(['name' => str_repeat('長', 60), 'open_date_comment' => str_repeat('補', 100)]);

        $this->save(area: '上野公園');
        $this->save(area: '代々木公園', open_date: '2026-10-21');

        [$both, $place] = $participant->notifications()->get()->sortByDesc(fn ($row) => $row->data['reason'] === 'date_and_place')->values()
            ->map(fn ($row): array => explode("\n", (string) NotificationPreview::for($row->data, $participant)->excerpt()));
        $this->assertCount(3, $both);
        $this->assertSame(['代々木公園', '代々木公園'], [$both[2], $place[1]]);
        $this->assertLessThanOrEqual(28, max(mb_strwidth($both[0]), mb_strwidth($both[1]), mb_strwidth($place[0])));
    }

    public function test_the_start_time_stands_between_the_day_and_the_note_and_a_change_queued_before_there_was_one_is_delivered(): void
    {
        $queued = str_replace(
            ['O:'.strlen(EventArrangements::class).':"'.EventArrangements::class.'":4:', 's:8:"openTime";N;'],
            ['O:'.strlen(EventArrangements::class).':"'.EventArrangements::class.'":3:', ''],
            serialize(EventArrangements::of($this->event)),
        );
        $this->assertStringNotContainsString('openTime', $queued);
        $previous = unserialize($queued);

        $this->assertNull($previous->changeTo(EventArrangements::of($this->event)));
        $this->assertSame('October 20, 2026 19:00-', $previous->dateLine('en'));

        $this->event->fill(['open_time' => '19:00', 'open_date_comment' => 'Bring a book']);
        $this->assertSame('October 20, 2026 19:00 Bring a book', EventArrangements::of($this->event)->dateLine('en'));
        $this->event->open_date_comment = '19:00-';
        $this->assertSame('date', $previous->changeTo(EventArrangements::of($this->event))?->value);
    }

    public function test_a_place_holding_a_long_run_of_spaces_can_still_be_edited(): void
    {
        $this->event->update(['area' => 'a'.str_repeat(' ', 20000).'b', 'open_date_comment' => str_repeat(' ', 20000).'x']);

        $this->save(area: 'Ueno', open_date_comment: '19:00-');

        $this->assertSame('Ueno', $this->event->fresh()->area);
    }

    public function test_a_notice_that_cannot_be_sent_leaves_the_rest_of_the_save_done(): void
    {
        $image = $this->event->images()->create(['file_id' => ($file = File::factory()->create())->getKey(), 'number' => 1]);
        Event::listen(EventArrangementsChanged::class, fn () => throw new RuntimeException('mail server down'));

        $this->actingAs($this->author)->post(route('group.events.update', $this->event), $this->form(['area' => 'Ueno', 'remove_images' => [$image->getKey()]]))->assertServerError();

        $this->assertSame('Ueno', $this->event->fresh()->area);
        $this->assertModelMissing($file);
    }
}
