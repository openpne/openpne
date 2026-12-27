<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\EnsureTokenMemberNotFrozen;
use App\Http\Middleware\RefuseLongMcpBody;
use App\Http\Middleware\ThrottleMcpByIp;
use App\Mcp\Servers\OpenPneServer;
use App\Models\Member;
use App\Models\Vendor\PersonalAccessToken;
use App\Support\Feature;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\ToolSearch;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use ReflectionProperty;
use RuntimeException;
use Tests\Concerns\CapturesSecurityLog;

/**
 * The gate is pinned on the two 405 stubs as well: the package registers them beside the POST,
 * where a middleware chained onto Mcp::web()'s return value would miss them.
 */
class McpEndpointTest extends McpTestCase
{
    use CapturesSecurityLog;

    /** @param  array<string, mixed>  $params */
    private function rpc(string $token, string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', $this->envelope($method, $params), $this->bearer($token));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function envelope(string $method, array $params = []): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];
    }

    /** @return array<string, string> */
    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer '.$token];
    }

    public function test_a_bearer_token_reaches_the_tool_list(): void
    {
        $member = Member::factory()->create();

        $this->rpc($this->token($member), 'tools/list')
            ->assertOk()
            ->assertSee('list-talk-rooms')
            ->assertSee('post-talk-message');
    }

    public function test_the_tool_list_is_one_page(): void
    {
        $registered = (new ReflectionProperty(OpenPneServer::class, 'tools'))->getDefaultValue();
        // No account has every tool: this one lacks those only a person answers for.
        $ai = Member::factory()->aiAccount()->create();
        $ai->forceFill(['proposes_since' => now(), 'proposes_settings_since' => now()])->save();
        $offered = array_filter($registered, static fn (string $tool): bool => ! app($tool)->onlyAsThePerson());

        $this->rpc($this->token($ai), 'tools/list')
            ->assertOk()
            ->assertJsonCount(count($offered), 'result.tools')
            ->assertJsonMissingPath('result.nextCursor');
    }

    public function test_a_tool_call_writes_through_the_endpoint(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);

        $this->rpc($this->token($member), 'tools/call', [
            'name' => 'post-talk-message',
            'arguments' => ['group_id' => $group->getKey(), 'body' => 'over the wire'],
        ])->assertOk();

        $this->assertDatabaseHas('group_messages', [
            'group_id' => $group->getKey(),
            'member_id' => $member->getKey(),
            'body' => 'over the wire',
        ]);
    }

    public function test_a_request_with_no_token_is_answered_401_rather_than_sent_to_a_login_form(): void
    {
        $this->postJson('/mcp', $this->envelope('tools/list'))
            ->assertUnauthorized()
            // The transport spec's challenge, attached outside the gate where the 401 is thrown; the
            // keyless form is OAuthKeysAbsentTest's.
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"')
            // The framework's JSON refusal, pinned because docs/internals/mcp.md names it.
            ->assertExactJson(['message' => 'Unauthenticated.']);

        // A request that does not ask for JSON gets a bodiless 401 rather than a login form: the
        // guest redirect is skipped for this path (bootstrap/app.php).
        $this->freshRequestState();
        $response = $this->post('/mcp', $this->envelope('tools/list'))->assertUnauthorized();
        $this->assertSame('', $response->getContent());
    }

    public function test_a_form_typed_body_past_the_limit_is_refused_before_authentication(): void
    {
        $send = fn (int $length) => $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], str_repeat('a', $length));
        require_once base_path('bootstrap/body-length-cap.php');

        $refused = $send(OPENPNE_MAX_BODY_BYTES + 1)->assertStatus(413);
        $this->assertSame(OPENPNE_BODY_TOO_LARGE_BODY, $refused->getContent());
        foreach (OPENPNE_BODY_TOO_LARGE_HEADERS as $name => $value) {
            $refused->assertHeader($name, $value);
        }

        $this->freshRequestState();
        $send(OPENPNE_MAX_BODY_BYTES)->assertUnauthorized();

        $this->freshRequestState();
        $json = json_encode(['pad' => str_repeat('a', OPENPNE_MAX_BODY_BYTES - 10)]);
        $this->assertSame(OPENPNE_MAX_BODY_BYTES, strlen($json));
        $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/json'], $json)->assertUnauthorized();
    }

    public function test_a_form_typed_body_with_too_many_names_is_refused_before_authentication(): void
    {
        require_once base_path('bootstrap/body-length-cap.php');
        $json = json_encode((object) range(0, OPENPNE_MAX_BODY_KEYS));

        $this->call('POST', '/mcp', [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $json)->assertStatus(413);
    }

    public function test_the_package_decodes_a_form_typed_body_as_json_rpc(): void
    {
        $envelope = json_encode($this->envelope('tools/list'));

        $this->call('POST', '/mcp', [], [], [], [
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token(Member::factory()->create()),
        ], $envelope)->assertOk()->assertSee('list-talk-rooms');
    }

    public function test_a_signed_in_member_session_alone_does_not_reach_the_endpoint(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');

        $this->postJson('/mcp', $this->envelope('tools/list'))->assertUnauthorized();
    }

    public function test_a_bearer_request_starts_no_session_and_sets_no_cookie(): void
    {
        // The suite runs on the array driver, which would keep a started session out of the DB
        // whatever the endpoint did; the database driver is what makes the absence observable.
        config(['session.driver' => 'database']);

        $response = $this->rpc($this->token(Member::factory()->create()), 'tools/list')->assertOk();

        $this->assertSame(0, DB::table(config('session.table'))->count());
        $this->assertSame([], $response->headers->getCookies());
    }

    public function test_every_method_on_the_path_is_gated_the_same_way(): void
    {
        $token = $this->token(Member::factory()->create());

        // A guard memoizes its user and the container outlives a request here, so each call below
        // is preceded by the fresh-worker reset — without it the second request inherits the first
        // one's answer to "who is this".
        foreach ([['GET', []], ['DELETE', []], ['POST', $this->envelope('tools/list')]] as [$method, $body]) {
            $this->freshRequestState();
            // The gate is on the group, not on the POST that Mcp::web() returns.
            $this->json($method, '/mcp', $body)->assertUnauthorized();
        }

        // With a token the two spec-mandated stubs answer 405 — the package's own answer, and so
        // proof the request reached it.
        foreach (['GET', 'DELETE'] as $method) {
            $this->freshRequestState();
            $this->json($method, '/mcp', [], $this->bearer($token))->assertStatus(405);
        }
    }

    public function test_a_token_without_the_read_ability_is_refused(): void
    {
        $token = Member::factory()->create()->createToken('mcp', ['reporting'])->plainTextToken;

        $this->rpc($token, 'tools/list')->assertForbidden();
    }

    public function test_a_wildcard_token_passes_the_ability_gate(): void
    {
        // Sanctum answers every `can()` with true for a wildcard token, which neither mint path can
        // produce (docs/internals/mcp.md, "Tokens and abilities").
        $token = Member::factory()->create()->createToken('mcp', ['*'])->plainTextToken;

        $this->rpc($token, 'tools/list')->assertOk();
    }

    public function test_a_valid_token_is_refused_from_an_origin_other_than_the_site_or_loopback(): void
    {
        config(['app.url' => 'https://sns.example']);
        $token = $this->token(Member::factory()->create());

        $cases = [
            'https://sns.example' => 200,
            'https://sns.example:443' => 200,
            'http://localhost:3000' => 200,
            'http://127.0.0.1:6274' => 200,
            'http://[::1]:3000' => 200,
            'http://sns.example' => 403,
            'https://evil.example' => 403,
            'https://sns.example.evil.example' => 403,
            'null' => 403,
        ];

        foreach ($cases as $origin => $status) {
            $this->postJson('/mcp', $this->envelope('tools/list'), $this->bearer($token) + ['Origin' => $origin])
                ->assertStatus($status);
        }

        foreach (['GET', 'DELETE'] as $method) {
            $this->json($method, '/mcp', [], $this->bearer($token) + ['Origin' => 'https://evil.example'])->assertForbidden();
        }

        $this->freshRequestState();
        $this->postJson('/mcp', $this->envelope('tools/list'), ['Origin' => 'https://evil.example'])->assertUnauthorized();
    }

    public function test_switching_the_unit_off_closes_the_endpoint_to_a_valid_token(): void
    {
        $token = $this->token(Member::factory()->create());
        $this->setSnsSetting(Feature::Mcp->settingKey(), false);

        $this->rpc($token, 'tools/list')->assertNotFound();
        $this->getJson('/mcp', $this->bearer($token))->assertNotFound();
        $this->json('DELETE', '/mcp', [], $this->bearer($token))->assertNotFound();
    }

    public function test_a_frozen_members_token_is_refused_even_if_the_row_survived(): void
    {
        $member = Member::factory()->create();
        $token = $this->token($member);

        // A ban deletes the tokens in the same transaction as the flag (RejectMemberLogin), so the
        // flag is set directly here: what is under test is the belt behind that sweep.
        $member->forceFill(['is_login_rejected' => true])->save();

        $this->rpc($token, 'tools/list')->assertUnauthorized();
    }

    public function test_the_per_ip_cap_applies_before_a_credential_is_seen(): void
    {
        config(['openpne.throttle.mcp_ip' => 1]);

        $this->postJson('/mcp', $this->envelope('tools/list'))->assertUnauthorized();
        // The framework's own throttle sits below Authenticate in the priority list, so only a
        // limiter outside that list can answer an unauthenticated caller at all.
        $this->postJson('/mcp', $this->envelope('tools/list'))->assertStatus(429);
    }

    public function test_members_who_share_an_address_do_not_spend_each_others_requests(): void
    {
        config(['openpne.throttle.mcp_ip' => 2, 'openpne.throttle.mcp' => 3]);
        [$first, $second] = [$this->token(Member::factory()->create()), $this->token(Member::factory()->create())];

        for ($i = 0; $i < 3; $i++) {
            $this->rpcAnew($first, 'tools/list')->assertOk();
            $this->rpcAnew($second, 'tools/list')->assertOk();
        }
        // Refused by its own limit, which is no refusal for the token.
        $this->rpcAnew($first, 'tools/list')->assertStatus(429);
        $this->rpcAnew($first, 'tools/list')->assertStatus(429);
        $this->rpcAnew($this->token(Member::factory()->create()), 'tools/list')->assertOk();
    }

    public function test_an_address_that_spent_its_refusals_is_refused_before_the_token_is_read(): void
    {
        config(['openpne.throttle.mcp_ip' => 2]);
        $token = $this->token(Member::factory()->create());

        $this->rpcAnew('1|wrong', 'tools/list')->assertUnauthorized();
        $this->rpcAnew($token, 'tools/list')->assertOk();
        $this->rpcAnew('1|wrong', 'tools/list')->assertUnauthorized();
        $this->rpcAnew('1|wrong', 'tools/list')->assertStatus(429)->assertHeader('Retry-After');
        $this->rpcAnew($token, 'tools/list')->assertStatus(429);

        $this->travel(61)->seconds();
        $this->rpcAnew($token, 'tools/list')->assertOk();
    }

    public function test_a_fault_of_the_site_counts_as_no_refusal(): void
    {
        config(['openpne.throttle.mcp_ip' => 1]);
        $token = $this->token(Member::factory()->create());
        $fail = true;
        PersonalAccessToken::retrieved(function () use (&$fail): void {
            throw_if($fail, new RuntimeException('The database is away.'));
        });

        $this->rpcAnew($token, 'tools/list')->assertInternalServerError();
        $fail = false;
        $this->rpcAnew($token, 'tools/list')->assertOk();
    }

    public function test_a_token_that_may_not_read_counts_as_refused(): void
    {
        config(['openpne.throttle.mcp_ip' => 1]);
        $token = Member::factory()->create()->createToken('no read', ['other'])->plainTextToken;

        $this->rpcAnew($token, 'tools/list')->assertForbidden();
        $this->rpcAnew($token, 'tools/list')->assertStatus(429);
    }

    /** A guard keeps the member of the request before, which only a test makes in one process. */
    private function rpcAnew(string $token, string $method): TestResponse
    {
        Auth::forgetGuards();

        return $this->rpc($token, $method);
    }

    public function test_the_per_token_cap_applies_once_a_credential_is_accepted(): void
    {
        $this->captureSecurityLog();
        config(['openpne.throttle.mcp' => 1, 'openpne.throttle.mcp_ip' => 100]);
        $member = Member::factory()->create();
        $token = $this->token($member);

        $this->rpc($token, 'tools/list')->assertOk();
        $refused = $this->rpc($token, 'tools/list')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertStringContainsString("Wait {$refused->headers->get('Retry-After')} seconds", (string) $refused->json('message'));
        $this->assertStringContainsString('1 are taken in a minute', (string) $refused->json('message'));
        // The bearer's member, though no member session guard resolved it.
        $this->assertEquals($member->getKey(), $this->assertOneSecurityEvent('throttle.hit')['member_id']);
    }

    public function test_the_gate_runs_in_the_declared_order_on_every_method(): void
    {
        $expected = [
            ThrottleMcpByIp::class,
            RefuseLongMcpBody::class,
            Authenticate::class,
            EnsureTokenMemberNotFrozen::class,
            CheckForAnyAbility::class,
            EnsureFeatureEnabled::class,
            ThrottleRequests::class,
            ValidateOrigin::class,
        ];
        $expectedOnPost = [...$expected, ValidateMcpHeaders::class];

        $router = app(Router::class);
        $seen = 0;

        foreach (Route::getRoutes() as $route) {
            if ($route->uri() !== 'mcp') {
                continue;
            }
            $seen++;

            $resolved = array_values(array_filter(
                array_map(fn (mixed $m): string => is_string($m) ? explode(':', $m)[0] : '', $router->gatherRouteMiddleware($route)),
                fn (string $m): bool => in_array($m, $expectedOnPost, true),
            ));

            // Not the order the group declares: the framework's priority list re-sorts Authenticate,
            // the feature gate and ThrottleRequests among themselves, and this is what comes out.
            $this->assertSame(in_array('POST', $route->methods(), true) ? $expectedOnPost : $expected, $resolved, "{$route->methods()[0]} /mcp");
        }

        $this->assertSame(3, $seen, 'Mcp::web should register a GET, a DELETE and a POST');
    }

    public function test_a_tool_a_site_adds_made_already_or_in_a_group_is_called_beside_the_others(): void
    {
        $tool = fn (string $name): Tool => new class($name) extends Tool
        {
            public function __construct(protected string $name) {}

            public function handle(): Response
            {
                return Response::text("this is {$this->name}");
            }
        };
        $this->app->resolving(OpenPneServer::class, function (OpenPneServer $server) use ($tool): void {
            (function () use ($tool): void {
                $this->tools = [...$this->tools, $tool('site-made'), ToolSearch::class => [$tool('site-grouped')]];
            })->call($server);
        });
        $token = $this->token(Member::factory()->create());

        $this->rpc($token, 'tools/call', ['name' => 'site-made', 'arguments' => []])->assertOk()->assertJsonPath('result.content.0.text', 'this is site-made');
        $this->rpc($token, 'tools/call', ['name' => 'list-talk-rooms', 'arguments' => []])->assertOk()->assertJsonPath('result.isError', false);
        $this->rpc($token, 'tools/call', ['name' => 'search_tools', 'arguments' => ['query' => 'grouped']])->assertOk()->assertSee('site-grouped');
    }
}
