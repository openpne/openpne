<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\External\AccountWatch;
use App\Features\Member\Actions\DisconnectAccountsByAdministrator;
use App\Mcp\McpAbilities;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\SiteCheck\SettingsCheck;
use App\Support\Housekeeping;
use App\Support\ReadOnlySite;
use App\Support\SnsSettingKey;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as OutboundRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Concerns\FakesSignInProvider;
use Tests\TestCase;

/** docs/internals/security.md, "Accounts stopped at the provider". */
class StoppedAccountTest extends TestCase
{
    use CapturesSecurityLog;
    use FakesSignInProvider;
    use RefreshDatabase;

    private Member $hanako;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpProvider();
        Member::factory()->create(['id' => 1]);
        $this->hanako = Member::factory()->create(['email' => 'hanako@example.com', 'password' => Hash::make('a-long-secret-of-hers')]);
        $this->app->setLocale('en');
        config(['openpne.surface_mode' => 'modern_only', 'openpne.sign_in_providers.company.signs_out_stopped' => 'true']);
    }

    private function signIn(?string $token = 'first', array $more = []): TestResponse
    {
        $this->queueMetadata();
        $sent = $this->leave($this->get('/login/with/company'));
        $this->answer = ($token === null ? [] : ['refresh_token' => $token]) + $more;

        return $this->comeBack($sent);
    }

    /** As the next request of the same browser. */
    private function open(string $url = '/member/config'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->get($url);
    }

    private function refuse(string $error = 'invalid_grant', int $status = 400): void
    {
        $this->queueResponse(new Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['error' => $error])));
    }

    /** @return array<string, string> */
    private function lastAsked(): array
    {
        parse_str((string) $this->outboundRequests[array_key_last($this->outboundRequests)]->getBody(), $body);

        return $body;
    }

    private function account(): ExternalAccount
    {
        return ExternalAccount::where('member_id', $this->hanako->getKey())->firstOrFail();
    }

    public function test_a_member_whose_account_is_stopped_is_logged_out_at_the_next_request_after_ten_minutes(): void
    {
        $this->connected();
        $this->signIn()->assertRedirect('/');
        $this->assertStringNotContainsString('first', (string) $this->account()->getRawOriginal('refresh_token'));
        $asked = count($this->outboundRequests);

        $this->travel(9)->minutes();
        $this->open()->assertOk();
        $this->assertCount($asked, $this->outboundRequests);

        $this->travel(2)->minutes();
        $this->queueJson(['access_token' => 'x']);
        $this->open()->assertOk();
        $this->assertSame(['grant_type' => 'refresh_token', 'refresh_token' => 'first'], $this->lastAsked());
        $this->open()->assertOk();
        $this->assertCount($asked + 1, $this->outboundRequests);

        $this->hanako->pushSubscriptions()->create(['endpoint' => 'https://push.example.com/1', 'public_key' => 'k', 'auth_token' => 't']);
        $this->captureSecurityLog();
        $this->travel(11)->minutes();
        $this->refuse();
        $this->open()->assertRedirect('/login');
        $this->open()->assertRedirect('/login');
        $this->assertCount($asked + 2, $this->outboundRequests);
        $this->assertNull($this->account()->refresh_token);
        $this->assertSame(0, $this->hanako->pushSubscriptions()->count());
        $this->assertEquals(['member_id' => $this->hanako->getKey(), 'provider' => 'company', 'reason' => 'invalid_grant'], array_intersect_key($this->assertOneSecurityEvent('external_account.stopped'), ['member_id' => 1, 'provider' => 1, 'reason' => 1]));
        $this->assertFalse($this->hanako->refresh()->is_login_rejected);
    }

    public function test_a_token_given_in_place_of_the_last_is_asked_with_next(): void
    {
        $this->connected();
        $this->signIn();
        $this->travel(11)->minutes();
        $this->queueJson(['refresh_token' => 'second']);
        $this->open()->assertOk();
        $this->travel(11)->minutes();
        $this->queueJson([]);
        $this->open()->assertOk();
        $this->assertSame('second', $this->lastAsked()['refresh_token']);
        $this->assertSame('second', $this->account()->refresh_token);
    }

    /** @return iterable<string, array{Response|ConnectException}> */
    public static function troubles(): iterable
    {
        yield 'no answer' => [new ConnectException('down', new OutboundRequest('POST', '/'))];
        yield 'a server\'s error' => [new Response(503, [], 'invalid_grant')];
        yield 'an error that names the grant with a server\'s status' => [new Response(500, [], '{"error":"invalid_grant"}')];
        yield 'a client refused' => [new Response(401, [], '{"error":"invalid_client"}')];
        yield 'no error named' => [new Response(400, [], '<html>')];
    }

    #[DataProvider('troubles')]
    public function test_the_providers_own_trouble_logs_nobody_out(Response|ConnectException $answer): void
    {
        $this->connected();
        $this->signIn();
        $this->travel(11)->minutes();
        $this->queueResponse($answer);
        $this->open()->assertOk();
        $this->assertSame('first', $this->account()->refresh_token);

        // Left alone for a minute, for everyone; then asked again when it is due.
        $asked = count($this->outboundRequests);
        ExternalAccount::query()->update(['asked_at' => now()->subHour()]);
        $this->open()->assertOk();
        $this->assertCount($asked, $this->outboundRequests);
        $this->travel(2)->minutes();
        $this->refuse('interaction_required');
        $this->open()->assertRedirect('/login');
    }

    public function test_an_answer_that_comes_after_a_new_sign_in_ends_nothing(): void
    {
        $this->connected();
        $this->signIn();
        $account = $this->account();
        $account->update(['asked_at' => now()->subHour()]);
        $this->refuse();
        // While the provider is being asked.
        DB::listen(function ($query) use ($account): void {
            static $once = false;
            if (! $once && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'asked_at') && ! str_contains($query->sql, 'stopped_at')) {
                $once = true;
                DB::table('external_accounts')->where('id', $account->id)->update(['refresh_token' => Crypt::encryptString('new')]);
            }
        });
        $this->open()->assertOk();
        $this->assertSame('new', $this->account()->refresh_token);
    }

    public function test_an_account_from_before_the_setting_is_logged_out_once(): void
    {
        $this->connected();
        $this->actingAs($this->hanako);
        $this->get('/member/config');
        $this->assertNotNull($this->account()->stopped_at);
        $this->assertSame(1, (int) $this->hanako->refresh()->session_generation);

        $this->post('/login', ['email' => 'hanako@example.com', 'password' => 'a-long-secret-of-hers']);
        $this->open()->assertOk();
        $this->travel(1)->days();
        $this->open()->assertOk();
        $this->assertNull($this->account()->stopped_at);
    }

    public function test_without_the_setting_nothing_is_asked_kept_or_ended(): void
    {
        config(['openpne.sign_in_providers.company.signs_out_stopped' => false]);
        $this->connected();
        $this->queueMetadata();
        $sent = $this->leave($this->get('/login/with/company'));
        $this->assertSame('openid email', $sent['scope']);
        $this->answer = ['refresh_token' => 'first'];
        $this->comeBack($sent)->assertRedirect('/');
        $this->assertNull($this->account()->getRawOriginal('refresh_token'));
        $asked = count($this->outboundRequests);
        $this->travel(1)->days();
        $this->open()->assertOk();
        $this->assertCount($asked, $this->outboundRequests);
    }

    public function test_the_sweep_asks_after_those_away_once_an_hour(): void
    {
        $this->connected();
        $this->account()->update(['refresh_token' => 'first', 'asked_at' => now()->subMinutes(59)]);
        $this->queueMetadata();
        $this->hanako->pushSubscriptions()->create(['endpoint' => 'https://push.example.com/1', 'public_key' => 'k', 'auth_token' => 't']);

        $this->get('/login');
        $this->assertSame([], $this->outboundRequests);
        $this->travel(2)->minutes();
        $this->refuse();
        $this->get('/login')->assertOk();
        $this->assertNotNull($this->account()->stopped_at);
        $this->assertSame(0, $this->hanako->pushSubscriptions()->count());
    }

    public function test_the_ai_connections_wait_until_the_member_signs_in_again(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, '1');
        $this->connected();
        $this->account()->update(['refresh_token' => 'first', 'asked_at' => now()->subHour()]);
        $ai = Member::factory()->create(['owner_member_id' => $this->hanako->getKey(), 'email' => null, 'password' => null]);
        $call = function (Member $as): TestResponse {
            $this->app['auth']->forgetGuards();

            return $this->withToken($as->createToken('x', McpAbilities::granted(readOnly: false))->plainTextToken)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        };
        $this->queueMetadata();
        $this->queueJson([]);
        $call($ai)->assertOk();

        $this->travel(11)->minutes();
        $this->refuse();
        $call($ai)->assertUnauthorized();
        $call($this->hanako)->assertUnauthorized();

        AccountWatch::signedIn($this->hanako);
        $call($ai)->assertOk();
    }

    public function test_the_person_goes_once_more_to_agree_where_no_token_came(): void
    {
        $this->connected();
        $again = $this->leave($this->signIn(null));
        $this->assertGuest('member');
        $this->assertSame('consent', $again['prompt']);
        $this->assertSame('openid email offline_access', $again['scope']);

        $this->answer = [];
        $this->comeBack($again)->assertRedirect('/');
        $this->open()->assertOk();
        $this->assertSame('sign_in_stopped_unasked', app(SettingsCheck::class)->watchedProviders()[0]->message);
        $this->travel(1)->days();
        $this->open()->assertOk();

        // Held from an earlier sign-in, as at Google, it is not asked for again.
        $this->account()->update(['refresh_token' => 'kept']);
        $this->post('/logout');
        $this->signIn(null)->assertRedirect('/');
        $this->assertSame('kept', $this->account()->refresh_token);
        $this->assertSame('sign_in_stopped', app(SettingsCheck::class)->watchedProviders()[0]->message);
    }

    public function test_a_token_that_ends_with_the_session_there_is_not_kept(): void
    {
        $this->connected();
        $this->assertSame('consent', $this->leave($this->signIn('short', ['refresh_expires_in' => 1800]))['prompt']);
    }

    public function test_google_is_asked_by_its_own_parameter(): void
    {
        config(['openpne.sign_in_providers' => ['google' => ['client_id' => 'site', 'client_secret' => 's', 'signs_out_stopped' => 'true'], 'line' => ['client_id' => 'site', 'client_secret' => 's', 'signs_out_stopped' => 'true']]]);
        $this->resolvesTo('accounts.google.com', ['142.250.0.1']);
        $google = 'https://accounts.google.com';
        $this->queueJson(['issuer' => $google, 'authorization_endpoint' => $google.'/auth', 'token_endpoint' => $google.'/token', 'jwks_uri' => $google.'/certs']);
        parse_str((string) parse_url((string) $this->get('/login/with/google')->headers->get('Location'), PHP_URL_QUERY), $sent);
        $this->assertSame(['offline', 'openid email', 'select_account'], [$sent['access_type'], $sent['scope'], $sent['prompt']]);

        $this->assertCount(1, AccountWatch::providers());
        $this->assertSame(['sign_in_stopped', 'sign_in_stopped_line'], array_column(app(SettingsCheck::class)->watchedProviders(), 'message'));
    }

    public function test_the_token_goes_once_the_setting_is_gone(): void
    {
        $this->connected();
        $this->account()->update(['refresh_token' => 'first', 'asked_at' => now(), 'stopped_at' => now()]);
        app(Housekeeping::class)->run();
        $this->assertSame('first', $this->account()->refresh_token);

        config(['openpne.sign_in_providers.company.signs_out_stopped' => false]);
        $this->assertFalse(AccountWatch::holdsBack($this->hanako));
        app(Housekeeping::class)->run();
        $this->assertSame([null, null, null], [$this->account()->refresh_token, $this->account()->asked_at, $this->account()->stopped_at]);
    }

    public function test_nothing_is_asked_while_the_site_is_read_only(): void
    {
        $this->connected();
        $this->account()->update(['refresh_token' => 'first', 'asked_at' => now()->subHour()]);
        // The tests that run beside this one share the usual one.
        $directory = sys_get_temp_dir().'/openpne-stopped-'.bin2hex(random_bytes(6));
        File::makeDirectory($directory.'/framework/views', recursive: true);
        $this->app->useStoragePath($directory);
        touch(ReadOnlySite::file());
        try {
            $this->actingAs($this->hanako)->get('/member/config');
            $this->assertSame([], $this->outboundRequests);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_taken_out_and_put_back_the_setting_begins_anew(): void
    {
        $this->connected();
        $this->account()->update(['asked_at' => now(), 'stopped_at' => now()]);
        config(['openpne.sign_in_providers.company.signs_out_stopped' => false]);
        $this->signIn()->assertRedirect('/');
        $this->assertNull($this->account()->asked_at);

        config(['openpne.sign_in_providers.company.signs_out_stopped' => 'true']);
        $this->open()->assertRedirect('/login');

        // The same by password.
        config(['openpne.sign_in_providers.company.signs_out_stopped' => false]);
        $this->post('/login', ['email' => 'hanako@example.com', 'password' => 'a-long-secret-of-hers']);
        $this->assertSame([null, null], [$this->account()->asked_at, $this->account()->stopped_at]);
    }

    public function test_who_is_logged_out_goes_on_to_the_page_they_asked_for(): void
    {
        config(['session.driver' => 'database']);
        $this->connected();
        $this->signIn();
        $cookie = $this->app['session']->getId();
        $this->account()->update(['asked_at' => now()->subHour()]);
        $this->refuse();
        $this->app['session']->flush();
        $this->app->forgetInstance('session.store');
        $this->app->forgetInstance('auth.driver');
        $this->app['auth']->forgetGuards();
        $this->withCookie((string) config('session.cookie'), $cookie)->get('/member/config')->assertRedirect('/login');
        $this->assertNotNull($this->account()->stopped_at);
        $row = DB::table('sessions')->where('id', $cookie)->sole();
        $this->assertNull($row->user_id);
        $this->assertStringEndsWith('/member/config', json_decode((string) base64_decode($row->payload), true)['url']['intended']);
    }

    public function test_a_disconnection_by_an_administrator_does_not_let_the_ai_back_in(): void
    {
        config(['openpne.sign_in_providers.company.owns_addresses' => 'true']);
        $this->connected();
        $this->account()->update(['asked_at' => now(), 'stopped_at' => now()]);
        $ai = Member::factory()->create(['owner_member_id' => $this->hanako->getKey(), 'email' => null, 'password' => null]);
        $this->hanako->createToken('x', McpAbilities::granted(readOnly: false));
        $ai->createToken('x', McpAbilities::granted(readOnly: false));
        $admin = Member::factory()->create(['admin_granted_at' => now()]);

        $this->assertSame(1, app(DisconnectAccountsByAdministrator::class)($this->hanako, $admin->refresh()));
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_a_provider_in_trouble_does_not_hold_up_another(): void
    {
        $partner = 'https://login.example.com/realms/partner';
        config(['openpne.sign_in_providers.partner' => ['issuer' => $partner, 'client_id' => 'site', 'client_secret' => 's', 'signs_out_stopped' => 'true']]);
        Member::factory()->count(60)->create()->each(fn (Member $member) => $this->connected('sub-'.$member->getKey(), $member)->update(['refresh_token' => 't', 'asked_at' => now()->subDay()]));
        $this->connected('at-partner', $this->hanako, $partner)->update(['refresh_token' => 't', 'asked_at' => now()->subHours(2)]);
        Cache::put('external-accounts.rest.'.hash('sha256', self::ISSUER), true, 60);
        $this->queueJson(['issuer' => $partner, 'authorization_endpoint' => $partner.'/auth', 'token_endpoint' => $partner.'/token', 'jwks_uri' => $partner.'/certs']);
        $this->refuse();

        app(AccountWatch::class)->sweep();
        $this->assertNotNull($this->account()->stopped_at);
        $this->assertCount(2, $this->outboundRequests);
    }

    public function test_two_names_of_one_issuer_are_not_asked(): void
    {
        config(['openpne.sign_in_providers.partner' => ['issuer' => self::ISSUER.'/', 'client_id' => 'other', 'client_secret' => 's']]);
        $this->assertSame([], AccountWatch::providers());
        $this->assertSame(['sign_in_stopped_shared'], array_column(app(SettingsCheck::class)->watchedProviders(), 'message'));
    }

    public function test_a_database_that_takes_no_write_is_still_read(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite can be made read-only inside the transaction of the test.');
        }
        config(['session.driver' => 'database', 'cache.default' => 'database']);
        $before = $this->connected();
        $running = new ReflectionProperty($this->app, 'isRunningInConsole');
        foreach ([['asked_at' => null], ['refresh_token' => 'first', 'asked_at' => now()->subHour()]] as $state) {
            $before->update($state);
            DB::statement('pragma query_only = 1');
            $running->setValue($this->app, false);
            try {
                $page = $this->actingAs($this->hanako)->get('/timeline');
            } finally {
                $running->setValue($this->app, true);
                DB::statement('pragma query_only = 0');
            }
            $page->assertOk();
        }
        $this->assertSame([], $this->outboundRequests);
    }
}
