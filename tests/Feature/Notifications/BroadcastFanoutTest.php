<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Listeners\Notifications\SendWebPushNudge;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\BroadcastFanout;
use App\Notifications\Push\WebPushNudge;
use App\Notifications\Timeline\TimelinePostedNotification;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class BroadcastFanoutTest extends TestCase
{
    use RefreshDatabase;

    private TimelinePost $post;

    protected function setUp(): void
    {
        parent::setUp();

        config(['webpush.vapid.public_key' => 'BPublic', 'webpush.vapid.private_key' => 'private', 'webpush.vapid.subject' => 'https://pne.example']);
        $this->post = TimelinePost::factory()->create();
    }

    /**
     * @param  list<string>  $channels
     * @param  (Closure(list<int>): void)|null  $written
     */
    private function fanOut(array $channels, ?Closure $written = null, int $chunk = 1000): void
    {
        (new BroadcastFanout(app(SendWebPushNudge::class), $chunk))->run(
            fn (): Builder => Member::query()->whereKeyNot($this->post->member_id),
            fn (): Closure => fn (): array => $channels,
            fn (array $via) => new TimelinePostedNotification($this->post, $this->post->member, $via),
            $written,
        );
    }

    private function withDevice(): Member
    {
        $member = Member::factory()->create();
        $member->updatePushSubscription('https://push.example/'.$member->getKey(), str_repeat('p', 87), str_repeat('a', 22), 'aes128gcm');

        return $member;
    }

    /** What the framework does when the connection is lost after the rows were stored and before the answer. */
    public function test_rows_sent_a_second_time_are_stored_once(): void
    {
        $member = Member::factory()->create();
        $id = Str::uuid();

        foreach ([1, 2] as $sent) {
            Str::createUuidsUsing(fn () => $id);
            try {
                $this->fanOut(['database']);
            } finally {
                Str::createUuidsNormally();
            }
        }

        $this->assertSame([(string) $id], $member->notifications()->pluck('id')->all());
    }

    public function test_the_statements_do_not_grow_with_the_audience(): void
    {
        $statements = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->fanOut(['database']);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        Member::factory()->count(5)->create();
        $statements(); // reads the settings too
        $few = $statements();
        Member::factory()->count(60)->create();

        $this->assertSame($few, $statements());
        $this->assertSame(5 + 5 + 65, DB::table('notifications')->count());
    }

    public function test_a_row_is_what_the_database_channel_stores(): void
    {
        $member = Member::factory()->create();
        $this->fanOut(['database']);
        $broadcast = $member->notifications()->sole();
        $broadcast->delete();

        $member->notifyNow(new TimelinePostedNotification($this->post, $this->post->member, ['database']));
        $channel = $member->notifications()->sole();

        $except = ['id', 'created_at', 'updated_at'];
        $this->assertSame(collect($channel->getAttributes())->except($except)->sortKeys()->all(), collect($broadcast->getAttributes())->except($except)->sortKeys()->all());
        $this->assertNotNull($broadcast->created_at);
    }

    public function test_every_row_is_written_before_the_first_mail(): void
    {
        Member::factory()->count(5)->create();
        $rowsAtMail = [];
        Event::listen(NotificationSent::class, function (NotificationSent $event) use (&$rowsAtMail): void {
            $this->assertSame('mail', $event->channel);
            $rowsAtMail[] = DB::table('notifications')->count();
        });

        $this->fanOut(['database', 'mail'], chunk: 2);

        $this->assertSame([5, 5, 5, 5, 5], $rowsAtMail);
    }

    public function test_only_members_with_a_device_are_pushed_to(): void
    {
        Notification::fake();
        $with = $this->withDevice();
        $without = Member::factory()->create();

        $this->fanOut(['database']);

        Notification::assertSentToTimes($with, WebPushNudge::class, 1);
        Notification::assertNothingSentTo($without);
    }

    public function test_a_row_read_before_its_push_is_not_pushed(): void
    {
        Notification::fake();
        $member = $this->withDevice();

        $this->fanOut(['database'], fn () => $member->notifications()->update(['read_at' => now()]));

        Notification::assertNothingSentTo($member);
    }

    public function test_a_member_who_wants_only_the_mail_gets_neither_row_nor_push(): void
    {
        Notification::fake();
        $member = $this->withDevice();

        $this->fanOut(['mail']);

        Notification::assertSentToTimes($member, TimelinePostedNotification::class, 1);
        Notification::assertNotSentTo($member, WebPushNudge::class);
        $this->assertSame(0, DB::table('notifications')->count());
    }
}
