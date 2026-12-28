<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Member;
use App\Notifications\Push\WebPushNudge;
use App\Providers\WebPushServiceProvider;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Minishlink\WebPush\VAPID;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/** Sent through this app's own provider and client factory, on a handler that reports its time as libcurl does. */
class PushPatienceTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{float, int|null}> path => the seconds it takes, and its status or null for no answer */
    private array $services = [];

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        $vapid = VAPID::createVapidKeys();
        config([
            'webpush.vapid.subject' => 'https://sns.example.com',
            'webpush.vapid.public_key' => $vapid['publicKey'],
            'webpush.vapid.private_key' => $vapid['privateKey'],
            'webpush.client_options' => ['handler' => HandlerStack::create($this->answer(...))],
        ]);
        $this->app->register(new WebPushServiceProvider($this->app), true);
    }

    public function test_a_device_whose_service_did_not_answer_rests_while_the_others_are_pushed(): void
    {
        $this->services = ['/silent' => [5.0, null], '/phone' => [0.1, 201]];
        $member = $this->memberWithDevices('/silent', '/phone');

        $this->nudge($member);
        $this->nudge($member);
        $this->nudge($member);
        $this->assertSame(['/silent', '/phone', '/silent', '/phone', '/phone'], $this->sent);

        $this->travel(11)->minutes();
        $this->nudge($member);
        $this->assertSame(['/silent', '/phone'], array_slice($this->sent, 5));
    }

    public function test_one_push_without_an_answer_does_not_silence_a_phone_that_answers_the_next(): void
    {
        $member = $this->memberWithDevices('/phone');

        for ($i = 0; $i < 3; $i++) {
            $this->services = ['/phone' => [5.0, null]];
            $this->nudge($member);
            $this->services = ['/phone' => [0.1, 201]];
            $this->nudge($member);
        }

        $this->assertCount(6, $this->sent);
    }

    public function test_many_silent_devices_are_tried_again_one_at_a_push(): void
    {
        $paths = array_map(static fn (int $i): string => '/silent-'.$i, range(1, 10));
        $this->services = array_fill_keys($paths, [5.0, null]);
        $member = $this->memberWithDevices(...$paths);

        for ($i = 0; $i < 6; $i++) {
            $this->nudge($member);
        }

        // 50 seconds, then 5 and 5: the minute is spent.
        $this->assertCount(12, $this->sent);
    }

    public function test_a_service_that_refuses_is_asked_again_at_the_next_push(): void
    {
        $this->services = ['/busy' => [0.1, 429]];
        $member = $this->memberWithDevices('/busy');

        $this->nudge($member);
        $this->nudge($member);

        $this->assertSame(['/busy', '/busy'], $this->sent);
    }

    public function test_a_connection_refused_at_once_does_not_silence_the_device(): void
    {
        $this->services = ['/phone' => [0.001, null]];
        $member = $this->memberWithDevices('/phone');

        for ($i = 0; $i < 10; $i++) {
            $this->nudge($member);
        }

        $this->assertCount(10, $this->sent);
    }

    public function test_a_service_that_is_down_rests_for_everybody_and_for_no_other_service(): void
    {
        $this->services = array_fill_keys(array_map(static fn (int $i): string => '/down-'.$i, range(1, 8)), [5.0, null]) + ['/phone' => [0.1, 201]];
        foreach (range(1, 8) as $i) {
            $this->nudge($this->memberWithDevices('/down-'.$i));
        }
        $this->assertCount(5, $this->sent);

        $other = $this->memberWithDevices('/phone');
        $other->pushSubscriptions()->update(['endpoint' => 'https://other.example.com/phone']);
        $this->nudge($other);
        $this->assertSame('/phone', end($this->sent));

        $this->travel(121)->seconds();
        $this->nudge($this->memberWithDevices('/phone'));
        $this->assertCount(7, $this->sent);
    }

    public function test_an_answer_starts_the_count_of_a_service_again(): void
    {
        for ($round = 0; $round < 3; $round++) {
            foreach (range(1, 4) as $i) {
                $path = "/failing-{$round}-{$i}";
                $this->services[$path] = [5.0, null];
                $this->nudge($this->memberWithDevices($path));
            }
            $this->services["/phone-{$round}"] = [0.1, 201];
            $this->nudge($this->memberWithDevices("/phone-{$round}"));
        }

        $this->assertCount(15, $this->sent);
    }

    public function test_answers_just_under_a_second_count_as_nearly_their_whole_time(): void
    {
        $this->services = ['/almost' => [0.95, 201]];
        $member = $this->memberWithDevices('/almost');

        for ($i = 0; $i < 100; $i++) {
            $this->nudge($member);
        }

        $this->assertCount(67, $this->sent);
    }

    public function test_a_lively_talk_reaches_every_working_device(): void
    {
        $this->services = ['/a' => [0.3, 201], '/b' => [0.3, 201], '/c' => [0.3, 201]];
        $member = $this->memberWithDevices('/a', '/b', '/c');

        for ($i = 0; $i < 200; $i++) {
            $this->nudge($member);
        }

        $this->assertCount(600, $this->sent);
    }

    /** An answer that comes just inside the timeout costs as much as none. */
    public function test_slow_answers_use_up_the_time_of_their_member_and_of_nobody_else(): void
    {
        $this->services = ['/slow-1' => [4.9, 201], '/slow-2' => [4.9, 201], '/phone' => [0.1, 201]];
        $slow = $this->memberWithDevices('/slow-1', '/slow-2');
        $other = $this->memberWithDevices('/phone');

        for ($i = 0; $i < 10; $i++) {
            $this->nudge($slow);
        }
        // 9.8 seconds a push: the seventh passes the minute.
        $this->assertCount(14, $this->sent);

        $this->nudge($other);
        $this->assertSame('/phone', end($this->sent));

        $this->travel(11)->minutes();
        $this->nudge($slow);
        $this->assertCount(17, $this->sent);
    }

    private function answer(RequestInterface $request, array $options): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $this->sent[] = $path;
        [$seconds, $status] = $this->services[$path];
        $response = $status === null ? null : new Response($status);
        $options['on_stats'](new TransferStats($request, $response, $seconds));

        return $response === null
            ? Create::rejectionFor(new ConnectException('timed out', $request))
            : Create::promiseFor($response);
    }

    private function memberWithDevices(string ...$paths): Member
    {
        $member = Member::factory()->create();
        foreach ($paths as $path) {
            $member->updatePushSubscription($this->origin($path).$path, VAPID::createVapidKeys()['publicKey'], 'YWJjZGVmZ2hpamtsbW5vcA', 'aes128gcm');
        }

        return $member;
    }

    /** The silent ones of a test have a service each: one host would rest as a whole. */
    private function origin(string $path): string
    {
        return str_starts_with($path, '/silent') ? 'https://'.ltrim($path, '/').'.example.com' : 'https://push.example.com';
    }

    private function nudge(Member $member): void
    {
        $member->fresh()?->notify(new WebPushNudge(['kind' => 'direct_message_received'], null));
    }
}
