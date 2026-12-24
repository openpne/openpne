<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Jobs\BroadcastTimelinePosted;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Queue\Broadcast;
use App\Queue\StoredDeliveries;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\TestCase;

/** The queue of a host without a worker (docs/internals/runtime.md, "Queue"). */
class DeferredQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'deferred']);
    }

    public function test_a_broadcast_holds_none_of_its_notifications_in_memory(): void
    {
        [$author, $reader] = Member::factory()->count(4)->create()->all();
        $held = [];
        Event::listen(NotificationSending::class, function () use (&$held): void {
            $held[] = count(app(DeferredCallbackCollection::class));
        });

        $this->publish($author);

        // One mail for each of the three others, with nothing but the callback now running held at any of them.
        $this->assertCount(3, $held);
        $this->assertLessThanOrEqual(1, max($held));
        $this->assertSame(3, DB::table('notifications')->count());
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $reader->getKey()]);
    }

    public function test_an_audience_waits_behind_the_other_jobs_of_the_request(): void
    {
        [$author, $named] = Member::factory()->count(4)->create()->all();
        $order = [];
        Event::listen(function (JobProcessed $event) use (&$order): void {
            $order[] = class_basename($event->job->resolveName());
        });
        // Asked for ahead of the post's own jobs, whatever order those come in.
        BroadcastTimelinePosted::dispatch((int) TimelinePost::factory()->create(['member_id' => $author->getKey()])->getKey());
        $named->notify(new FriendRequestedNotification($author));

        $this->publish($author);

        $audience = array_search('TimelinePostedNotification', $order, true);
        $this->assertIsInt($audience);
        $this->assertContains('SyncLinkCard', array_slice($order, 0, $audience));
        $this->assertContains('FriendRequestedNotification', array_slice($order, 0, $audience));
        $this->assertNotContains('SyncLinkCard', array_slice($order, $audience));
    }

    public function test_every_broadcast_job_says_that_it_is_one(): void
    {
        foreach (glob(app_path('Jobs/Broadcast*.php')) ?: [] as $file) {
            $this->assertTrue(is_a('App\\Jobs\\'.basename($file, '.php'), Broadcast::class, true), $file);
        }
    }

    public function test_a_delivery_that_fails_is_reported_and_the_rest_still_arrive(): void
    {
        Exceptions::fake();
        [$author, $first, $second] = Member::factory()->count(3)->create()->all();
        Event::listen(function (NotificationSending $event) use ($first): void {
            if ($event->channel === 'mail' && $first->is($event->notifiable)) {
                throw new RuntimeException('The mail server refused it.');
            }
        });

        $this->publish($author);

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'The mail server refused it.');
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $first->getKey()]);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $second->getKey()]);
        $this->assertSame([$first->getKey()], $this->waiting(), 'the one that failed is kept for another try');
    }

    public function test_a_broadcast_leaves_its_mails_to_the_process_that_is_sending(): void
    {
        $sent = $this->recordMails();
        [$author, $first, $second] = Member::factory()->count(3)->create()->all();
        $sending = Cache::lock('deferred-deliveries', 60);
        $sending->get();

        $this->publish($author);

        $this->assertSame([], $sent());
        $this->assertSame([$first->getKey(), $second->getKey()], $this->waiting());
        $this->assertSame(3 - 1, DB::table('notifications')->count(), 'the rows wait for nobody');

        $sending->release();
        $this->actingAs($first)->get(route('unread.counts'))->assertOk();

        $this->assertSame([$first->getKey(), $second->getKey()], $sent());
        $this->assertSame([], $this->waiting());
        $this->assertTrue(Cache::lock('deferred-deliveries', 60)->get(), 'released again');
    }

    public function test_deliveries_a_stopped_process_was_at_are_sent_later_and_once(): void
    {
        $sent = $this->recordMails();
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $sending = Cache::lock('deferred-deliveries', 60);
        $sending->get();
        $this->publish($author);
        $sending->release();
        app(StoredDeliveries::class)->queue()->pop('deferred-mail');

        // Taken a moment ago: whoever took it may still be sending it.
        $this->actingAs($reader)->get(route('unread.counts'))->assertOk();
        $this->assertSame([], $sent());

        $this->travel(91)->seconds();
        $this->actingAs($reader)->get(route('unread.counts'))->assertOk();
        $this->actingAs($reader)->get(route('unread.counts'))->assertOk();
        $this->assertSame([$reader->getKey()], $sent());
    }

    public function test_a_delivery_that_keeps_failing_is_given_up(): void
    {
        Exceptions::fake();
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $tries = 0;
        Event::listen(function (NotificationSending $event) use (&$tries): void {
            if ($event->channel === 'mail') {
                $tries++;

                throw new RuntimeException('The mail server is down.');
            }
        });

        $this->publish($author);
        foreach (range(1, 5) as $ignored) {
            $this->travel(61)->seconds();
            $this->actingAs($reader)->get(route('unread.counts'))->assertOk();
        }

        $this->assertSame(3, $tries);
        $this->assertSame([], $this->waiting());
    }

    public function test_a_process_that_goes_on_to_a_later_post_reads_the_settings_again(): void
    {
        config(['cache.default' => 'database']);
        [$author] = Member::factory()->count(2)->create()->all();
        $enabled = [];
        Event::listen(function (NotificationSent $event) use (&$enabled): void {
            if ($event->channel !== 'mail') {
                return;
            }
            $enabled[] = app(MailTemplateService::class)->isEnabled(MailTemplate::DirectMessageReceived);
            if (count($enabled) === 1) {
                // What other requests do meanwhile: an administrator switches a mail off, and somebody posts.
                DB::table('mail_templates')->insert(['key' => MailTemplate::DirectMessageReceived->value, 'is_enabled' => false]);
                DB::table('cache')->delete();
                $this->travel(1)->seconds();
                app(StoredDeliveries::class)->store([new SendQueuedNotifications($event->notifiable, $event->notification, ['mail'])]);
            }
        });

        $this->publish($author);

        $this->assertSame([true, false], $enabled);
    }

    public function test_pushes_go_ahead_of_mails(): void
    {
        config(['webpush.vapid.public_key' => 'BPublic', 'webpush.vapid.private_key' => 'private', 'webpush.vapid.subject' => 'https://pne.example']);
        $order = [];
        Event::listen(function (NotificationSending $event) use (&$order): bool {
            $order[] = class_basename($event->channel);

            return false;
        });
        [$author, $reader] = Member::factory()->count(3)->create()->all();
        $reader->updatePushSubscription('https://push.example/1', str_repeat('p', 87), str_repeat('a', 22), 'aes128gcm');
        $sending = Cache::lock('deferred-deliveries', 60);
        $sending->get();
        $this->publish($author);
        $this->publish($author);
        $sending->release();

        app(StoredDeliveries::class)->send();

        $this->assertSame(['WebPushChannel', 'WebPushChannel', 'mail', 'mail', 'mail', 'mail'], $order);
    }

    public function test_a_site_closed_for_an_update_sends_nothing_more(): void
    {
        // Not the file, which the tests running beside this one would see.
        config(['app.maintenance' => ['driver' => 'cache', 'store' => 'array']]);
        $sent = $this->recordMails();
        [$author] = Member::factory()->count(4)->create()->all();
        Event::listen(function (NotificationSent $event): void {
            if ($event->channel === 'mail') {
                app()->maintenanceMode()->activate([]);
            }
        });

        $this->publish($author);

        $this->assertCount(1, $sent());
        $this->assertCount(2, $this->waiting());
    }

    /** Jobs an earlier `database` setting left in its queue are months old, and nobody wants them now. */
    public function test_jobs_of_another_queue_are_left_alone(): void
    {
        $sent = $this->recordMails();
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        config(['queue.default' => 'database']);
        $reader->notify(new FriendRequestedNotification($author));
        config(['queue.default' => 'deferred']);
        $old = DB::table('jobs')->count();
        $this->assertGreaterThan(0, $old);

        $this->publish($author);

        $this->assertSame([$reader->getKey()], $sent());
        $this->assertSame($old, DB::table('jobs')->count());
    }

    public function test_the_mail_templates_are_read_once_for_a_whole_broadcast(): void
    {
        config(['cache.default' => 'database']);
        [$author] = Member::factory()->count(4)->create()->all();
        app(MailTemplateService::class)->isEnabled(MailTemplate::TimelinePostingNotified);
        $this->app->forgetScopedInstances();
        $reads = 0;
        DB::listen(function ($query) use (&$reads): void {
            $reads += (int) (str_contains($query->sql, 'mail_templates') || str_contains(implode(' ', array_filter($query->bindings, is_string(...))), 'mail_templates'));
        });

        $this->publish($author);

        $this->assertSame(1, $reads);
    }

    /** @return Closure(): list<int> the members mailed so far */
    private function recordMails(): Closure
    {
        $mailed = [];
        Event::listen(function (NotificationSent $event) use (&$mailed): void {
            if ($event->channel === 'mail') {
                $mailed[] = $event->notifiable->getKey();
            }
        });

        return function () use (&$mailed): array {
            return $mailed;
        };
    }

    /** @return list<int> the members whose stored delivery waits */
    private function waiting(): array
    {
        return DB::table('jobs')->orderBy('id')->pluck('payload')
            ->map(fn (string $payload): int => (int) unserialize(json_decode($payload, true)['data']['command'])->notifiables->sole()->getKey())
            ->all();
    }

    private function publish(Member $author): void
    {
        $this->actingAs($author)->post(route('timeline.store'), ['body' => 'hello', 'visibility' => 1])->assertRedirect();
    }
}
