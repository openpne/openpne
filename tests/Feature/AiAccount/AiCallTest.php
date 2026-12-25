<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Features\AiAccount\Calls\CallBrief;
use App\Features\AiAccount\Calls\CallPlace;
use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Features\AiAccount\Calls\HeldCall;
use App\Features\AiAccount\Calls\RecordCall;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Mcp\McpAbilities;
use App\Models\AiCall;
use App\Models\AiCallDelivery;
use App\Models\AiCallDestination;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Outbound\SafeHttpFetcher;
use App\Queue\StoredDeliveries;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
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
        $this->assertSame(0, AiCallDelivery::whereNull('given_up_at')->count());

        $destination->refresh()->update(['failures' => 9, 'failed_at' => null]);
        $this->queueResponse(new Response(404));
        $this->mention($this->caller);
        $this->assertNotNull($destination->refresh()->paused_at);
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
    }

    public function test_a_client_polls_for_calls(): void
    {
        $token = $this->ai->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(false))->plainTextToken;
        $names = $this->events($token, 'events/list', []);
        $this->assertSame('openpne.called', $names->json('result.events.0.name'));

        $cursor = $this->events($token, 'events/poll', ['name' => 'openpne.called', 'cursor' => null])->json('result.cursor');
        $message = $this->mention($this->caller);
        $page = $this->events($token, 'events/poll', ['name' => 'openpne.called', 'cursor' => $cursor]);
        $this->assertSame([$message->getKey()], array_column(array_column($page->json('result.events'), 'data'), 'placeId'));
        $this->assertSame([], $this->events($token, 'events/poll', ['name' => 'openpne.called', 'cursor' => $page->json('result.cursor')])->json('result.events'));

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

        $this->app->bind(CallSender::class, fn () => new class($this->fakeFetcher()) extends CallSender
        {
            public function confirms(string $url, #[\SensitiveParameter] string $secret): bool
            {
                return true;
            }
        });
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
