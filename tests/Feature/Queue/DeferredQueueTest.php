<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Jobs\BroadcastTimelinePosted;
use App\Jobs\FetchLinkCard;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Queue\Broadcast;
use App\Queue\StoredDeliveries;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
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
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

/** The queue of a host without a worker (docs/internals/runtime.md, "Queue"). */
class DeferredQueueTest extends TestCase
{
    use FakesWebPushTransport;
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
        app(StoredDeliveries::class)->queue()->pop('deferred-3-mail');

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
                app(StoredDeliveries::class)->storeBroadcast([new SendQueuedNotifications($event->notifiable, $event->notification, ['mail'])]);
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

    public function test_a_mail_to_one_member_waits_for_no_broadcast(): void
    {
        $order = [];
        Event::listen(function (NotificationSending $event) use (&$order): bool {
            $order[] = class_basename($event->notification);

            return false;
        });
        [$author, $reader] = $this->requested(others: 1);
        $sending = Cache::lock('deferred-deliveries', 60);
        $sending->get();
        $this->publish($author);
        $this->afterAResponse(fn () => app(StoredDeliveries::class)->storeSingle(new SendQueuedNotifications($reader, new FriendRequestedNotification($author), ['mail'])));
        $sending->release();

        app(StoredDeliveries::class)->send();

        $this->assertSame(['FriendRequestedNotification', 'TimelinePostedNotification', 'TimelinePostedNotification'], $order);
    }

    /** A mail server that does not answer holds the process that asks it, and it must be the only one. */
    public function test_a_mail_to_one_member_is_left_to_the_process_that_is_sending(): void
    {
        $sent = $this->recordMails();
        [$author, $reader] = $this->requested();
        $sending = Cache::lock('deferred-deliveries', 60);
        $sending->get();

        $this->afterAResponse(fn () => $reader->notify(new FriendRequestedNotification($author)));

        $this->assertDatabaseHas('notifications', ['notifiable_id' => $reader->getKey()]);
        $this->assertSame([], $sent());
        $this->assertSame([$reader->getKey()], $this->waiting());

        $sending->release();
        $this->actingAs($author)->get(route('unread.counts'))->assertOk();
        $this->assertSame([$reader->getKey()], $sent());
    }

    #[TestWith(['send'])]
    #[TestWith(['resume'])]
    public function test_what_is_stored_as_the_sender_ends_is_not_left_behind(string $by): void
    {
        $sent = $this->recordMails();
        [$author, $reader] = $this->requested();
        $deliveries = app(StoredDeliveries::class);
        $mail = fn (): SendQueuedNotifications => new SendQueuedNotifications($reader, new FriendRequestedNotification($author), ['mail']);
        $deliveries->storeSingle($mail());
        $late = false;
        // The delete of the lock's row is the moment another process, finding it taken, has just given up.
        config(['cache.default' => 'database']);
        DB::beforeExecuting(function (string $query) use (&$late, $deliveries, $mail): void {
            if (! $late && str_contains($query, 'delete from') && str_contains($query, 'cache_locks')) {
                $late = true;
                $deliveries->storeSingle($mail());
            }
        });

        $deliveries->{$by}();

        $this->assertTrue($late);
        $this->assertCount(2, $sent());
        $this->assertSame([], DB::table('jobs')->pluck('id')->all());
    }

    public function test_link_cards_are_fetched_by_one_process_of_their_own(): void
    {
        $this->app->make(SnsSettingService::class)->put(SnsSettingKey::LinkCardEnabled, true);
        $sent = $this->recordMails();
        [$author, $reader] = $this->requested();
        $card = LinkCard::factory()->pending()->create(['url' => 'https://127.0.0.1/']);
        $fetching = Cache::lock('deferred-link-cards', 60);
        $fetching->get();

        $this->afterAResponse(function () use ($card, $author, $reader): void {
            FetchLinkCard::dispatch($card->id);
            $reader->notify(new FriendRequestedNotification($author));
        });

        $this->assertSame([$reader->getKey()], $sent(), 'mails do not wait for a page that is slow to answer');
        $this->assertSame(['deferred-link-card'], DB::table('jobs')->pluck('queue')->all());
        $this->assertNull($card->fresh()->fetched_at);

        $fetching->release();
        app(StoredDeliveries::class)->send();

        $this->assertSame([], DB::table('jobs')->pluck('queue')->all());
        $this->assertNotNull($card->fresh()->fetched_at);
    }

    public function test_the_link_card_of_a_post_does_not_wait_for_the_mails_about_it(): void
    {
        $this->app->make(SnsSettingService::class)->put(SnsSettingKey::LinkCardEnabled, true);
        [$author] = Member::factory()->count(3)->create()->all();
        $order = [];
        Event::listen(function (JobProcessed $event) use (&$order): void {
            $order[] = class_basename($event->job->resolveName());
        });

        $this->actingAs($author)->post(route('timeline.store'), ['body' => 'see https://127.0.0.1/', 'visibility' => 1])->assertRedirect();

        $this->assertSame(['FetchLinkCard', 'TimelinePostedNotification', 'TimelinePostedNotification'], array_slice($order, -3));
    }

    /** A worker's job ends with whatever is deferred being run, and these are sent from in there. */
    public function test_a_mail_sent_ahead_of_a_broadcast_does_not_make_it_run_twice(): void
    {
        [$owner, $author, $reader] = Member::factory()->count(3)->create()->all();
        $topic = GroupTopic::factory()->create(['member_id' => $owner->getKey()]);
        foreach ([$owner, $author, $reader] as $member) {
            GroupMember::factory()->create(['group_id' => $topic->group_id, 'member_id' => $member->getKey()]);
        }
        $sent = $this->recordMails();
        $rows = null;
        Event::listen(function (NotificationSending $event) use (&$rows): void {
            if ($event->channel === 'mail') {
                $rows ??= DB::table('notifications')->count();
            }
        });

        $this->actingAs($author)->post(route('group.topics.comment.store', $topic), ['body' => 'hello'])->assertRedirect();

        $this->assertSame([$owner->getKey(), $reader->getKey()], $sent());
        $this->assertSame(2, DB::table('notifications')->count());
        $this->assertSame(2, $rows, 'no row waits for a mail server');
    }

    public function test_a_direct_message_is_mailed_and_pushed_once(): void
    {
        $this->configureVapid();
        $transport = $this->fakeWebPushTransport();
        $sent = $this->recordMails();
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $reader->updatePushSubscription('https://push.example.com/1', str_repeat('k', 87), str_repeat('a', 22), 'aes128gcm');

        $this->actingAs($author)->post(route('message.chat.store', $reader), ['body' => 'hello']);

        $this->assertSame([$reader->getKey()], $sent());
        $this->assertCount(1, $transport->sent);
    }

    /** Whoever asked for a password reset cannot sign in to have it sent. */
    public function test_a_guests_request_sends_what_was_left_behind(): void
    {
        $sent = $this->recordMails();
        [$author, $reader] = $this->requested();
        app(StoredDeliveries::class)->storeSingle(new SendQueuedNotifications($reader, new FriendRequestedNotification($author), ['mail']));

        $this->get('/login')->assertOk();

        $this->assertSame([$reader->getKey()], $sent());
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
        // The jobs of a post are told by the second they were stored in, and a broadcast over two of them reads twice.
        $this->freezeSecond();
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

    /** Under Apache's mod_fcgid the member gets the answer only once the process is done (docs/internals/runtime.md, "Queue"). */
    public function test_an_answer_that_waits_for_the_process_is_not_held_back_for_every_mail(): void
    {
        $sent = $this->recordMails();
        [$author, $reader] = Member::factory()->count(5)->create()->all();

        $this->startedAsFastCgi(secondsAgo: 4);
        $this->publish($author);
        $this->assertCount(1, $sent(), 'one goes with each request, however slow the site is');

        $this->actingAs($reader)->get(route('timeline.index'))->assertOk();
        $this->assertCount(2, $sent(), 'nobody else may come to send them');

        $this->actingAs($reader)->get(route('unread.counts'))->assertOk();
        $this->assertCount(4, $sent(), 'nobody waits for this one');
        $this->assertSame([], $this->waiting());
    }

    public function test_an_answer_that_waits_leaves_broadcasts_to_the_requests_nobody_waits_for(): void
    {
        $sent = $this->recordMails();
        [$author, $reader] = $this->requested(others: 3);
        $this->startedAsFastCgi(secondsAgo: 21);
        $this->actingAs($reader)->get(route('unread.counts'))->assertOk();

        $this->publish($author);
        $this->actingAs($reader)->get(route('timeline.index'))->assertOk();
        $this->assertSame([], $sent());

        $this->actingAs($reader)->get(route('unread.counts'))->assertOk();
        $this->assertCount(1, $sent());

        $mail = new SendQueuedNotifications($reader, new FriendRequestedNotification($author), ['mail']);
        app(StoredDeliveries::class)->storeSingle($mail);
        $this->actingAs($author)->get(route('timeline.index'))->assertOk();
        $this->assertSame($reader->getKey(), $sent()[1] ?? null, 'a mail to one member still goes at once');
        $this->assertCount(2, $sent());

        $this->travel(6)->minutes();
        $this->actingAs($reader)->get(route('timeline.index'))->assertOk();
        $this->assertCount(3, $sent(), 'no such request came for a while');
    }

    public function test_an_answer_that_is_out_before_the_mails_leaves_none(): void
    {
        $sent = $this->recordMails();
        [$author] = Member::factory()->count(4)->create()->all();

        $this->withServerVariables(['REQUEST_TIME_FLOAT' => microtime(true) - 60]);
        $this->publish($author);

        $this->assertCount(3, $sent());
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

    /** @return array{Member, Member} somebody, and whom they have asked to be a friend */
    private function requested(int $others = 0): array
    {
        [$author, $reader] = Member::factory()->count(2 + $others)->create()->all();
        $reader->friendRequestsReceived()->attach($author);

        return [$author, $reader];
    }

    private function afterAResponse(Closure $queue): void
    {
        $queue();
        app(DeferredCallbackCollection::class)->invoke();
    }

    /** What php-cgi reports under mod_fcgid. */
    private function startedAsFastCgi(int $secondsAgo): void
    {
        $this->withServerVariables(['FCGI_ROLE' => 'RESPONDER', 'REQUEST_TIME_FLOAT' => microtime(true) - $secondsAgo]);
    }

    private function publish(Member $author): void
    {
        $this->actingAs($author)->post(route('timeline.store'), ['body' => 'hello', 'visibility' => 1])->assertRedirect();
    }
}
