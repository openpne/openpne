<?php

declare(strict_types=1);

namespace Tests\Feature\Queue;

use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Defer\DeferredCallbackCollection;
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

    public function test_a_broadcast_sends_each_notification_as_it_goes_and_holds_none(): void
    {
        [$author, $reader] = Member::factory()->count(4)->create()->all();
        $held = [];
        Event::listen(NotificationSending::class, function () use (&$held): void {
            $held[] = count(app(DeferredCallbackCollection::class));
        });

        $this->publish($author);

        // One mail and one row for each of the three others, with nothing but the running broadcast held at any of them.
        $this->assertCount(6, $held);
        $this->assertSame([max($held)], array_values(array_unique($held)));
        $this->assertSame(3, DB::table('notifications')->count());
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $reader->getKey()]);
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

    private function publish(Member $author): void
    {
        $this->actingAs($author)->post(route('timeline.store'), ['body' => 'hello', 'visibility' => 1])->assertRedirect();
    }
}
