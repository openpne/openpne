<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Features\AiAccount\Calls\CallBrief;
use App\Features\AiAccount\Calls\CallEvent;
use App\Features\AiAccount\Calls\CallPlace;
use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Features\AiAccount\Calls\HeldCall;
use App\Features\AiAccount\Calls\RecordCall;
use App\Features\AiAccount\Serializers\AiCallSerializer;
use App\Features\Diary\Actions\CreateComment;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Mcp\McpAbilities;
use App\Mcp\OAuth\Connections;
use App\Models\AiCall;
use App\Models\AiCallDelivery;
use App\Models\AiCallDestination;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\Friend\FriendRequestedNotification;
use App\Outbound\OutboundException;
use App\Outbound\SafeHttpFetcher;
use App\Outbound\WaitAllowance;
use App\Queue\StoredDeliveries;
use App\Support\Feature;
use App\Support\Housekeeping;
use App\Support\SnsSettingKey;
use Closure;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\FakesOutboundTransport;
use Tests\TestCase;

/** Telling an AI account's program that it was called (docs/internals/ai-calls.md). */
class AiCallTest extends TestCase
{
    use FakesOutboundTransport;
    use RefreshDatabase;

    private Member $owner;

    private Member $ai;

    private Member $caller;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'deferred']);
        $this->app->bind(SafeHttpFetcher::class, fn (): SafeHttpFetcher => $this->fakeFetcher());
        $this->resolvesTo('bot.example.net', ['93.184.216.34']);
        $this->resolvesTo('inside.example.net', ['10.0.0.5']);
        $this->resolvesTo('api.anthropic.com', ['160.79.104.10']);

        $this->owner = Member::factory()->create();
        $this->ai = Member::factory()->aiAccount($this->owner)->create(['name' => 'Sora']);
        $this->caller = Member::factory()->create();
        $this->group = Group::factory()->create();
        $this->join($this->ai, $this->caller);
    }

    private function join(Member ...$members): void
    {
        foreach ($members as $member) {
            GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);
        }
    }

    private function destination(DestinationKind $kind = DestinationKind::Webhook, string $url = 'https://bot.example.net/hook'): AiCallDestination
    {
        return AiCallDestination::create(['member_id' => $this->ai->getKey(), 'kind' => $kind, 'url' => $url, 'secret' => $kind === DestinationKind::ClaudeTask ? 'sk-ant-oat01-x' : CallSender::newSecret()]);
    }

    private function mention(Member $by, ?Member $whom = null): GroupMessage
    {
        $whom ??= $this->ai;
        $handle = '@'.$whom->name;
        $message = app(CreateGroupMessage::class)($by, $this->group, $handle.' the secret plan?', [['member_id' => (int) $whom->getKey(), 'offset' => 0, 'length' => mb_strlen($handle)]]);
        $this->finish();

        return $message;
    }

    /** What the end of a request runs. */
    private function finish(): void
    {
        app(DeferredCallbackCollection::class)->invoke();
    }

    public function test_a_mention_reaches_the_receiver_signed_and_without_a_word_of_it(): void
    {
        $destination = $this->destination();
        $this->queueResponse(new Response(204));

        $message = $this->mention($this->caller);

        $this->assertCount(1, $this->outboundRequests);
        $request = $this->outboundRequests[0];
        $body = (string) $request->getBody();
        $this->assertSame('POST', $request->getMethod());
        $this->assertStringNotContainsString('secret plan', $body);
        $this->assertStringNotContainsString($this->caller->name, $body);
        $event = json_decode($body, true);
        $this->assertSame(['talk-message', $message->getKey(), $this->group->getKey(), false], [$event['data']['place'], $event['data']['placeId'], $event['data']['groupId'], $event['data']['callerIsAi']]);
        $signed = $request->getHeaderLine('webhook-id').'.'.$request->getHeaderLine('webhook-timestamp').'.'.$body;
        $this->assertSame('v1,'.base64_encode(hash_hmac('sha256', $signed, base64_decode(substr($destination->secret, 6)), true)), $request->getHeaderLine('webhook-signature'));
        $this->assertNotNull(AiCallDelivery::sole()->delivered_at);
    }

    public function test_an_answer_to_its_message_calls_it_once_and_so_does_a_direct_message(): void
    {
        $this->destination();
        $said = GroupMessage::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->ai->getKey()]);

        app(CreateGroupMessage::class)($this->caller, $this->group, 'Thank you', inReplyTo: $said);
        $this->finish();
        app(CreateGroupMessage::class)($this->caller, $this->group, '@Sora yes', [['member_id' => (int) $this->ai->getKey(), 'offset' => 0, 'length' => 5]], inReplyTo: $said);
        $this->finish();
        app(CreateGroupMessage::class)($this->caller, $this->group, 'To nobody');
        $this->finish();

        $this->assertSame([CallPlace::TalkMessage, CallPlace::TalkMessage], AiCall::pluck('place')->all());
    }

    public function test_a_claude_task_is_started_with_its_token_and_never_twice(): void
    {
        $this->destination(DestinationKind::ClaudeTask, 'https://api.anthropic.com/v1/claude_code/routines/trig_01abc/fire');
        $this->queueResponse(new ConnectException('timed out', new Request('POST', 'https://api.anthropic.com')));

        $this->mention($this->caller);

        $this->assertSame('Bearer sk-ant-oat01-x', $this->outboundRequests[0]->getHeaderLine('Authorization'));
        $this->assertSame(['text'], array_keys(json_decode((string) $this->outboundRequests[0]->getBody(), true)));
        $this->assertNotNull(AiCallDelivery::sole()->given_up_at);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_receiver_that_is_down_is_tried_again_later_and_in_the_end_paused(): void
    {
        $destination = $this->destination();
        $down = fn () => $this->queueResponse(new Response(503));

        $down();
        $this->mention($this->caller);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertNull(AiCallDelivery::sole()->given_up_at);

        // A second call in the same minute does not dial it.
        $this->mention($this->caller);
        $this->assertCount(1, $this->outboundRequests);

        foreach ([1, 2] as $ignored) {
            $this->travel(61)->seconds();
            $down();
            app(StoredDeliveries::class)->resume();
        }
        [$first, $second] = AiCallDelivery::orderBy('id')->get()->all();
        $this->assertSame([3, '503', false], [$first->attempts, $first->result, $first->given_up_at === null]);
        $this->assertSame([0, 'waiting', true], [$second->attempts, $second->result, $second->given_up_at === null]);

        // Nothing is wrong with the second: it goes out as soon as the receiver is back.
        $this->travel(61)->seconds();
        $this->queueResponse(new Response(200));
        app(StoredDeliveries::class)->resume();
        $this->assertNotNull($second->refresh()->delivered_at);
        $this->assertSame(0, $destination->refresh()->failures);

        $destination->refresh()->update(['failures' => 9, 'failed_at' => null]);
        $this->queueResponse(new Response(404));
        $this->mention($this->caller);
        $this->assertNotNull($destination->refresh()->paused_at);
    }

    public function test_where_a_worker_runs_slow_receivers_of_one_owner_use_up_their_own_time_alone(): void
    {
        config(['queue.default' => 'database']);
        $destination = $this->destination();
        $elsewhere = Member::factory()->aiAccount()->create(['name' => 'Umi']);
        $this->join($elsewhere);
        AiCallDestination::create(['member_id' => $elsewhere->getKey(), 'kind' => DestinationKind::Webhook, 'url' => 'https://bot.example.net/other', 'secret' => CallSender::newSecret()]);
        WaitAllowance::callsFor((int) $this->owner->getKey())->spend(60);

        $this->mention($this->caller);
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
        $this->assertCount(0, $this->outboundRequests);
        $delivery = AiCallDelivery::sole();
        $this->assertSame([0, 'waiting', null], [$delivery->attempts, $delivery->result, $delivery->given_up_at]);
        $this->assertSame(0, $destination->fresh()->failures);

        $this->queueResponse(new Response(204));
        $this->mention($this->caller, $elsewhere);
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
        $this->assertCount(1, $this->outboundRequests);

        $this->travel(11)->minutes();
        $this->queueResponse(new Response(204));
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
        $this->assertNotNull($delivery->fresh()->delivered_at);
    }

    #[TestWith(['database', true])]
    #[TestWith(['deferred', false])]
    public function test_the_time_a_receiver_takes_is_counted_where_mails_wait_behind_it(string $queue, bool $counted): void
    {
        config(['queue.default' => $queue]);
        $this->destination();
        WaitAllowance::callsFor((int) $this->owner->getKey())->spend(59.98);
        $sender = $this->createMock(CallSender::class);
        $sender->expects($this->once())->method('send')->willReturnCallback(function (): never {
            usleep(30_000);

            throw OutboundException::failed('No answer.');
        });
        $this->app->instance(CallSender::class, $sender);

        $this->mention($this->caller);
        $this->artisan('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

        $this->assertSame($counted, WaitAllowance::callsFor((int) $this->owner->getKey())->isSpent());
    }

    public function test_calls_that_only_waited_neither_pause_the_receiver_nor_wait_for_ever(): void
    {
        $destination = $this->destination();
        $this->queueResponse(new Response(503));
        for ($i = 0; $i < 12; $i++) {
            $this->mention($this->caller);
        }
        $this->assertCount(1, $this->outboundRequests);
        $this->assertSame([null, 0], [$destination->refresh()->paused_at, $destination->failures]);

        $destination->update(['failed_at' => now()->addMinutes(61)]);
        $this->travel(61)->minutes();
        app(StoredDeliveries::class)->resume();
        $this->assertSame(0, AiCallDelivery::whereNull('given_up_at')->count());
        $this->assertSame([null, 0], [$destination->refresh()->paused_at, $destination->failures]);
        $this->assertDatabaseCount('jobs', 0);
    }

    #[TestWith([504, 1])]
    #[TestWith([500, 1])]
    #[TestWith([503, 2])]
    #[TestWith([429, 2])]
    public function test_a_claude_task_is_asked_again_only_when_it_turned_the_call_away(int $status, int $asked): void
    {
        $this->destination(DestinationKind::ClaudeTask, 'https://api.anthropic.com/v1/claude_code/routines/trig_01abc/fire');
        $this->queueResponse(new Response($status));
        $this->mention($this->caller);
        $this->travel(61)->seconds();
        $this->queueResponse(new Response(200));
        app(StoredDeliveries::class)->resume();
        $this->assertCount($asked, $this->outboundRequests);
    }

    public function test_a_claude_task_is_not_started_again_by_who_takes_over_from_a_stopped_process(): void
    {
        $this->destination(DestinationKind::ClaudeTask, 'https://api.anthropic.com/v1/claude_code/routines/trig_01abc/fire');
        $call = app(RecordCall::class)($this->ai, $this->caller, CallPlace::DirectMessage, 1);
        $attempts = null;
        $sender = $this->createMock(CallSender::class);
        $sender->method('send')->willReturnCallback(function () use (&$attempts): never {
            $attempts = AiCallDelivery::sole()->attempts;

            throw new RuntimeException('stopped');
        });
        $this->app->instance(CallSender::class, $sender);
        $this->finish();
        $this->assertSame(1, $attempts, 'written down before it is sent');
        $this->assertNull(AiCallDelivery::sole()->given_up_at);

        $this->app->forgetInstance(CallSender::class);
        $this->travel(10)->minutes();
        app(StoredDeliveries::class)->resume();
        $this->assertCount(0, $this->outboundRequests);
        $this->assertSame('no-answer', $call->deliveries()->sole()->result);
    }

    public function test_a_receiver_that_says_it_is_gone_is_paused_with_that_reason(): void
    {
        $this->destination();
        $this->queueResponse(new Response(410));
        $this->mention($this->caller);
        $this->assertSame('gone', AiCallSerializer::panel($this->ai)['destination']['state']);
    }

    public function test_a_password_mail_does_not_wait_for_slow_receivers(): void
    {
        $order = [];
        Event::listen(function (JobProcessed $event) use (&$order): void {
            $order[] = $event->job->getQueue();
        });
        $this->destination();
        $this->queueResponse(new Response(200));
        $busy = Cache::lock('deferred-ai-calls', 60);
        $busy->get();
        $this->mention($this->caller);
        $busy->release();
        $order = [];
        app(StoredDeliveries::class)->storeSingle(new SendQueuedNotifications($this->caller, new FriendRequestedNotification($this->owner), ['mail']));

        app(StoredDeliveries::class)->resume();

        $this->assertSame(['deferred-1-single', 'deferred-ai-call'], $order);
    }

    public function test_an_address_inside_is_refused_and_a_redirect_not_followed(): void
    {
        $this->destination(url: 'https://inside.example.net/hook');
        $this->mention($this->caller);
        $this->assertCount(0, $this->outboundRequests);
        $this->assertSame('refused', AiCallDelivery::sole()->result);

        AiCallDestination::query()->delete();
        $this->destination();
        $this->queueResponse(new Response(302, ['Location' => 'https://inside.example.net/']));
        $this->mention($this->caller);
        $this->assertCount(1, $this->outboundRequests);
        $this->assertSame('302', AiCallDelivery::sole()->result);
    }

    public function test_ai_accounts_do_not_keep_each_other_going(): void
    {
        $other = Member::factory()->aiAccount()->create(['name' => 'Umi']);
        $this->join($other);

        $this->mention($other);
        $this->assertSame(HeldCall::ByAi, AiCall::latest('id')->first()->held);

        $this->ai->forceFill(['is_callable_by_ai' => true])->save();
        $other->forceFill(['is_callable_by_ai' => true])->save();
        $this->mention($this->caller);

        // Each answers whenever it is told.
        $told = 0;
        [$from, $to] = [$this->ai, $other];
        for ($turn = 0; $turn < 20; $turn++) {
            $this->travel(1)->seconds();
            $this->mention($from, $to);
            if (AiCall::latest('id')->first()->held !== null) {
                break;
            }
            $told++;
            [$from, $to] = [$to, $from];
        }
        $this->assertSame(HeldCall::Loop, AiCall::latest('id')->first()->held);
        $this->assertSame(RecordCall::TALK_RUN - 1, $told);
    }

    public function test_ai_accounts_that_visit_each_others_diaries_come_to_an_end(): void
    {
        // Two of the steps below are as long as the span that is looked back over, so not one second may pass by itself.
        $this->freezeSecond();
        [$other, $reporter] = Member::factory()->count(2)->aiAccount()->create(['is_callable_by_ai' => true])->all();
        $this->ai->forceFill(['is_callable_by_ai' => true])->save();
        $goRound = function () use ($other, $reporter): int {
            [$from, $to] = [$this->ai, $other];
            for ($told = 0; $told < 30 && $this->visit($from, $to)->held === null; $told++) {
                $this->travel(15)->minutes();
                // One that nobody calls does not set them going again.
                $this->visit($reporter, $this->ai);
                [$from, $to] = [$to, $from];
            }

            return $told;
        };

        $this->visit($this->caller, $this->ai);
        // The first is still told of the person's call when it writes for the second and the third time.
        $this->assertSame(RecordCall::CHAIN + 2, $goRound());
        $this->assertSame(HeldCall::Loop, AiCall::latest('id')->first()->held);

        $this->assertNull($this->visit($this->caller, $this->ai)->held);
        $this->assertNull($this->visit($this->ai, $other)->held, 'a person asked for it');
    }

    public function test_reports_by_the_hour_go_through_though_each_is_answered(): void
    {
        $this->ai->forceFill(['is_callable_by_ai' => true])->save();
        $reporter = Member::factory()->aiAccount()->create(['is_callable_by_ai' => true]);

        for ($hour = 0; $hour < 24; $hour++) {
            $this->assertNull($this->visit($reporter, $this->ai)->held);
            $this->travel(5)->minutes();
            $this->assertNull($this->visit($this->ai, $reporter)->held);
            $this->travel(55)->minutes();
        }
    }

    private function visit(Member $by, Member $whom): AiCall
    {
        $diary = Diary::where('member_id', $whom->getKey())->first() ?? Diary::factory()->create(['member_id' => $whom->getKey()]);
        app(CreateComment::class)($by, $diary, 'Thank you for coming.');
        $this->finish();

        return AiCall::latest('id')->first();
    }

    public function test_one_member_calls_it_only_so_often(): void
    {
        for ($i = 0; $i <= RecordCall::PER_CALLER_AN_HOUR; $i++) {
            $last = app(RecordCall::class)($this->ai, $this->caller, CallPlace::DirectMessage, $i + 1);
        }
        $this->assertSame(HeldCall::TooMany, $last->held);
        $this->assertNull(app(RecordCall::class)($this->ai, $this->owner, CallPlace::DirectMessage, 99)->held);
    }

    public function test_the_owner_alone_sets_it_up_and_a_receiver_has_to_confirm(): void
    {
        $url = "/member/config/ai/{$this->ai->getKey()}/calls";
        $this->actingAs($this->caller, 'member')->postJson($url, ['url' => 'https://bot.example.net/hook'])->assertNotFound();

        $this->actingAs($this->owner, 'member');
        $this->postJson($url, ['url' => 'https://api.anthropic.com/v1/messages', 'token' => 'x'])->assertJsonValidationErrors('url');
        $this->postJson($url, ['url' => 'https://api.anthropic.com/v1/claude_code/routines/trig_01/fire'])->assertJsonValidationErrors('token');
        $brief = CallBrief::for($this->ai);
        $this->assertStringContainsString(url('/mcp'), $brief);
        $this->assertStringContainsString('openpne.called', $brief);
        $secret = $this->postJson($url, ['url' => 'https://bot.example.net/hook'])->assertCreated()->json('secret');
        $this->assertTrue(CallSender::isSecret($secret));

        $this->mention($this->caller);
        $this->assertCount(0, $this->outboundRequests);

        $this->queueJson(['ok' => true]);
        $this->post($url.'/start')->assertSessionHasErrors('destination');
        $this->assertNotNull(AiCallDestination::sole()->paused_at);

        // Nothing but the challenge goes to one that has not confirmed, and nothing at all while the feature is off.
        $dialled = count($this->outboundRequests);
        $this->post($url.'/test')->assertSessionHasErrors('destination');
        AiCallDestination::sole()->update(['paused_at' => null]);
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, false);
        $this->post($url.'/test')->assertSessionHasErrors('destination');
        $this->post($url.'/start')->assertSessionHasErrors('destination');
        $this->assertCount($dialled, $this->outboundRequests);
    }

    public function test_the_page_opens_with_an_address_that_cannot_be_read_any_more(): void
    {
        $this->destination();
        $foreign = (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString('x');
        AiCallDestination::query()->toBase()->update(['url' => $foreign]);

        $this->assertNull(AiCallSerializer::panel($this->ai)['destination']);
        $this->mention($this->caller);
        $this->assertSame('ended', AiCallDelivery::sole()->result);
    }

    public function test_a_message_of_somebody_who_has_left_asks_for_nothing(): void
    {
        $call = app(RecordCall::class)($this->ai, $this->caller, CallPlace::DirectMessage, 1);
        $call->forceFill(['caller_id' => null])->save();
        $this->assertStringContainsString('Do nothing', CallEvent::howToAnswer($call));
    }

    public function test_a_client_polls_for_calls(): void
    {
        $token = $this->ai->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(false))->plainTextToken;
        $names = $this->events($token, 'events/list', []);
        $this->assertStringContainsString('name is missing', $this->events($token, 'events/poll', [])->json('error.message'));
        $this->assertStringContainsString('mode webhook', $this->events($token, 'events/subscribe', ['name' => 'openpne.called', 'delivery' => ['url' => 'https://bot.example.net/h']])->json('error.message'));
        $this->assertStringContainsString('delivery.url is missing', $this->events($token, 'events/unsubscribe', ['name' => 'openpne.called', 'id' => 'sub_1'])->json('error.message'));
        $this->assertSame('openpne.called', $names->json('result.events.0.name'));

        $cursor = $this->events($token, 'events/poll', ['name' => 'openpne.called', 'cursor' => null])->json('result.cursor');
        $message = $this->mention($this->caller);
        $page = $this->events($token, 'events/poll', ['name' => 'openpne.called', 'cursor' => $cursor]);
        $this->assertSame([$message->getKey()], array_column(array_column($page->json('result.events'), 'data'), 'placeId'));
        $this->assertSame([], $this->events($token, 'events/poll', ['name' => 'openpne.called', 'cursor' => $page->json('result.cursor')])->json('result.events'));

        foreach ([PHP_INT_MAX, -5] as $age) {
            $this->events($token, 'events/poll', ['name' => 'openpne.called', 'cursor' => '0', 'maxAgeMs' => $age])->assertOk()->assertJsonMissingPath('error');
        }

        $person = $this->caller->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(false))->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->assertSame([], $this->events($person, 'events/list', [])->json('result.events'));
        $this->assertSame(-32023, $this->events($person, 'events/poll', ['name' => 'openpne.called', 'cursor' => null])->json('error.code'));
    }

    public function test_a_subscription_is_confirmed_and_ends_with_the_token_it_was_asked_with(): void
    {
        $token = $this->ai->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(false));
        $ask = ['name' => 'openpne.called', 'delivery' => ['mode' => 'webhook', 'url' => 'https://bot.example.net/hook', 'secret' => CallSender::newSecret()], 'cursor' => null];

        $this->queueJson(['challenge' => 'something else']);
        $this->assertSame('challenge_failed', $this->events($token->plainTextToken, 'events/subscribe', $ask)->json('error.data.reason'));

        $this->everyReceiverConfirms();
        $first = $this->events($token->plainTextToken, 'events/subscribe', $ask)->assertOk()->json('result.id');
        $this->assertSame($first, $this->events($token->plainTextToken, 'events/subscribe', $ask)->json('result.id'));

        $this->queueResponse(new Response(200));
        $before = count($this->outboundRequests);
        $this->mention($this->caller);
        $this->assertSame($first, $this->outboundRequests[$before]->getHeaderLine('X-MCP-Subscription-Id'));

        $token->accessToken->delete();
        $this->mention($this->caller);
        $this->assertCount($before + 1, $this->outboundRequests);
    }

    public function test_two_requests_for_the_same_address_make_one_subscription(): void
    {
        $token = $this->ai->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(false))->plainTextToken;
        $ask = $this->subscription();
        $other = fn () => $this->events($token, 'events/subscribe', $ask);
        // The other one comes while the receiver of the first has yet to answer.
        $this->everyReceiverConfirms(function () use (&$other): void {
            [$now, $other] = [$other, null];
            $now && $now();
        });

        $this->events($token, 'events/subscribe', $ask)->assertJsonMissingPath('error');
        $this->assertSame(1, AiCallDestination::count());
        $this->events($token, 'events/unsubscribe', $ask)->assertJsonMissingPath('error');
        $this->assertSame(0, AiCallDestination::count());
    }

    public function test_ended_subscriptions_take_no_place_and_do_not_come_back(): void
    {
        $this->everyReceiverConfirms();
        foreach (range(1, 6) as $i) {
            $token = $this->ai->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(false));
            $this->app['auth']->forgetGuards();
            $this->events($token->plainTextToken, 'events/subscribe', $this->subscription("https://bot.example.net/{$i}"))->assertJsonMissingPath('error');
            $token->accessToken->delete();
        }
        $this->assertSame(1, AiCallDestination::count());
        $this->travel(8)->days();
        app(Housekeeping::class)->run();
        $this->assertSame(0, AiCallDestination::count());

        $client = Client::factory()->asPublic()->create();
        Passport::token()->forceFill(['id' => 'access', 'user_id' => $this->ai->getKey(), 'client_id' => $client->getKey(), 'scopes' => ['mcp:use'], 'revoked' => false, 'expires_at' => now()->addHour()])->save();
        $this->destination(DestinationKind::Subscription)->update(['credential' => 'client:'.$client->getKey(), 'expires_at' => now()->addDay()]);
        $this->assertTrue(Connections::revoke($this->owner, (string) $client->getKey(), (int) $this->ai->getKey()));
        $this->assertSame(0, AiCallDestination::count());
    }

    public function test_a_client_that_subscribes_again_is_told_what_it_missed(): void
    {
        $this->everyReceiverConfirms();
        $token = $this->ai->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(false))->plainTextToken;
        $ask = $this->subscription();
        $ask['cursor'] = $this->events($token, 'events/subscribe', $ask)->json('result.cursor');

        $this->queueResponse(new Response(200));
        $this->mention($this->caller);
        $this->assertFalse($this->events($token, 'events/subscribe', $ask)->json('result.truncated'));

        AiCallDestination::sole()->update(['expires_at' => now()]);
        $this->mention($this->caller);
        $this->assertTrue($this->events($token, 'events/subscribe', $ask)->json('result.truncated'));
    }

    /** @return array<string, mixed> */
    private function subscription(string $url = 'https://bot.example.net/hook'): array
    {
        return ['name' => 'openpne.called', 'delivery' => ['mode' => 'webhook', 'url' => $url, 'secret' => CallSender::newSecret()], 'cursor' => null];
    }

    private function everyReceiverConfirms(?Closure $meanwhile = null): void
    {
        $this->app->bind(CallSender::class, fn () => new class($this->fakeFetcher(), $meanwhile) extends CallSender
        {
            public function __construct(SafeHttpFetcher $fetcher, private readonly ?Closure $meanwhile)
            {
                parent::__construct($fetcher);
            }

            public function confirms(string $url, #[\SensitiveParameter] string $secret): bool
            {
                $this->meanwhile && ($this->meanwhile)();

                return true;
            }
        });
    }

    public function test_a_subscription_to_an_address_inside_is_refused_without_dialling(): void
    {
        $token = $this->ai->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(false))->plainTextToken;
        $answer = $this->events($token, 'events/subscribe', ['name' => 'openpne.called', 'delivery' => ['mode' => 'webhook', 'url' => 'https://inside.example.net/hook', 'secret' => CallSender::newSecret()], 'cursor' => null]);

        $this->assertNotNull($answer->json('error.code'));
        $this->assertCount(0, $this->outboundRequests);
        $this->assertSame(0, AiCallDestination::listening()->count());
    }

    public function test_nothing_is_kept_or_sent_while_mcp_is_off(): void
    {
        $this->destination();
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, false);
        $this->mention($this->caller);
        $this->assertDatabaseCount('ai_calls', 0);
        $this->assertFalse(Feature::Mcp->enabled());
    }

    private function events(string $token, string $method, array $params)
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method])
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params + ['_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => (object) [],
            ]]]);
    }
}
