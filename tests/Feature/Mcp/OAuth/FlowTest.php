<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\OAuth;

use App\Auth\Reauth\ReauthPurpose;
use App\Features\AiAccount\Calls\CallCredential;
use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Http\Requests\OAuth\ConsentRequest;
use App\Mcp\McpAbilities;
use App\Models\AiCallDestination;
use App\Models\Member;
use App\Models\OAuthConsentRequest;
use App\Support\SnsSettingKey;
use Defuse\Crypto\Crypto;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CapturesSecurityLog;

class FlowTest extends OAuthTestCase
{
    use CapturesSecurityLog;

    private const MISSING_WRITE = 'This token may only read';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
    }

    public function test_registration_takes_https_or_a_loopback_address_and_nothing_else(): void
    {
        $this->registerClient(['https://claude.ai/api/mcp/auth_callback']);
        $this->registerClient(['http://localhost:3118/callback']);
        $this->registerClient(['http://127.0.0.1:65000/cb']);

        foreach (['http://client.example/cb', 'https://client.example/cb#frag', 'http://127.0.0.1/cb#frag', 'claude://cb', "https://client.example/c\tb"] as $uri) {
            $this->postJson('/oauth/register', ['redirect_uris' => [$uri]])
                ->assertStatus(400)
                ->assertJsonPath('error', 'invalid_redirect_uri');
        }
    }

    public function test_a_registration_and_an_approval_are_each_logged_once(): void
    {
        $viewer = Member::factory()->create();
        $this->captureSecurityLog();

        $client = $this->registerClient(['https://client.example/callback', 'http://127.0.0.1:65000/cb']);
        $registered = $this->assertOneSecurityEvent('oauth.client.registered');
        $this->assertEquals([$client['client_id'], 'client.example 127.0.0.1'], [$registered['client_id'], $registered['redirect_hosts']]);

        [, $challenge] = $this->pkce();
        $this->redirectQuery($this->consent($viewer, $this->authorizeUrl($client['client_id'], $challenge), ['actor' => 'self', 'read_only' => '1']));

        $approved = $this->assertOneSecurityEvent('oauth.consent.approved');
        $this->assertEquals(
            [$viewer->getKey(), $viewer->getKey(), $client['client_id'], true],
            [$approved['member_id'], $approved['actor_id'], $approved['client_id'], $approved['read_only']],
        );
    }

    /** @return array<string, array{string}> */
    public static function linkedPrompts(): array
    {
        // The index-wrapped values are `login` only after Passport trims each value by its index's digits.
        return [
            'login' => ['prompt=login'],
            'login beside consent' => ['prompt=consent%20login'],
            'login wrapped in its index, first' => ['prompt=0login'],
            'login wrapped in its index, second' => ['prompt=consent%201login1'],
            'none' => ['prompt=none'],
            'an array' => ['prompt%5B%5D=login'],
        ];
    }

    #[DataProvider('linkedPrompts')]
    public function test_a_linked_prompt_leaves_the_session_on_the_consent_screen(string $query): void
    {
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();

        $this->logInMember($viewer)->get($this->authorizeUrl($client['client_id'], $challenge).'&'.$query)
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('auth/oauth-authorize'));
        $this->assertAuthenticatedAs($viewer, 'member');
    }

    public function test_the_consent_screen_withholds_creation_once_the_site_cap_is_reached(): void
    {
        $viewer = Member::factory()->create();
        Member::factory()->aiAccount()->create();
        $this->setSnsSetting(SnsSettingKey::AiAccountCapacity, 1);
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();

        $this->logInMember($viewer)->get($this->authorizeUrl($client['client_id'], $challenge))
            ->assertInertia(fn ($page) => $page->where('actors.canCreate', false));
    }

    public function test_a_guest_meets_the_login_screen_before_consent(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();

        $this->get($this->authorizeUrl($client['client_id'], $challenge))->assertRedirect(route('login'));

        parse_str((string) parse_url($this->authorizeUrl($client['client_id'], $challenge), PHP_URL_QUERY), $sent);
        parse_str((string) parse_url((string) session('url.intended'), PHP_URL_QUERY), $kept);
        $this->assertStringStartsWith(url('/oauth/authorize?'), (string) session('url.intended'));
        $this->assertEquals($sent, $kept);
    }

    /** On a registered client, a bad scope would otherwise send the guest to the client's redirect URI. */
    #[DataProvider('guestRequestsPassportWouldRefuse')]
    public function test_a_guest_is_sent_to_log_in_before_passport_reads_the_request(string $case): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $url = match ($case) {
            'unknown client' => $this->authorizeUrl('00000000-0000-4000-8000-000000000000', $challenge),
            'bad scope' => $this->authorizeUrl($client['client_id'], $challenge, 'admin'),
            'no parameters' => '/oauth/authorize',
        };

        $this->get($url)->assertRedirect(route('login'));

        parse_str((string) parse_url($url, PHP_URL_QUERY), $sent);
        parse_str((string) parse_url((string) session('url.intended'), PHP_URL_QUERY), $kept);
        $this->assertSame(url('/oauth/authorize'), strtok((string) session('url.intended'), '?'));
        $this->assertEquals($sent, $kept);
        $this->assertSame(0, OAuthConsentRequest::count());
    }

    /** @return array<string, array{string}> */
    public static function guestRequestsPassportWouldRefuse(): array
    {
        return ['unknown client' => ['unknown client'], 'bad scope' => ['bad scope'], 'no parameters' => ['no parameters']];
    }

    public function test_a_guest_is_counted_by_address_before_the_login_redirect(): void
    {
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $url = $this->authorizeUrl($client['client_id'], $challenge);

        for ($i = 0; $i < 60; $i++) {
            $this->get($url)->assertRedirect(route('login'));
        }

        $this->get($url)->assertStatus(429);
    }

    public function test_the_consent_screen_names_the_host_and_offers_the_viewers_ai_accounts(): void
    {
        $viewer = Member::factory()->create();
        $mine = Member::factory()->aiAccount($viewer)->create(['name' => 'Mine']);
        Member::factory()->aiAccount()->create(['name' => 'Theirs']);
        $client = $this->registerClient(name: 'Claude');
        [, $challenge] = $this->pkce();

        $this->logInMember($viewer)->get($this->authorizeUrl($client['client_id'], $challenge))
            ->assertInertia(fn ($page) => $page
                ->component('auth/oauth-authorize')
                ->where('client.name', 'Claude')
                ->where('client.host', 'client.example')
                ->where('actors.canCreate', true)
                ->has('actors.aiAccounts', 1)
                ->where('actors.aiAccounts.0.id', $mine->getKey())
                ->has('authToken')
                ->has('csrfToken'));
    }

    public function test_connecting_as_an_existing_ai_account_speaks_for_it(): void
    {
        $viewer = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($viewer)->create();

        $tokens = $this->connect($viewer, ['actor' => 'ai:'.$aiAccount->getKey()]);

        $this->rpc($tokens['access_token'], 'tools/list')->assertOk()->assertSee('list-talk-rooms');
        $row = Passport::token()->newQuery()->where('user_id', $aiAccount->getKey())->sole();
        $this->assertEqualsCanonicalizing(['mcp:use', McpAbilities::READ, McpAbilities::WRITE, McpAbilities::MEMBER, McpAbilities::MESSAGES], $row->scopes);
        // Past the ability gate: the refusal is the room's, not the token's.
        $this->callTool($tokens['access_token'], 'mark-talk-read', ['group_id' => 999999, 'message_id' => 1])
            ->assertOk()->assertDontSee(self::MISSING_WRITE);
    }

    public function test_connecting_as_a_new_ai_account_creates_it_first(): void
    {
        $viewer = Member::factory()->create();

        $tokens = $this->connect($viewer, ['actor' => 'new', 'name' => 'Scout']);

        $created = Member::query()->where('owner_member_id', $viewer->getKey())->sole();
        $this->assertSame('Scout', $created->name);
        $this->assertSame((string) $created->getKey(), (string) Passport::token()->newQuery()->sole()->user_id);
        $this->rpc($tokens['access_token'], 'tools/list')->assertOk();
    }

    public function test_connecting_as_yourself_speaks_for_the_viewer(): void
    {
        $viewer = Member::factory()->create();

        $tokens = $this->connect($viewer, ['actor' => 'self']);

        $this->assertSame((string) $viewer->getKey(), (string) Passport::token()->newQuery()->sole()->user_id);
        $this->rpc($tokens['access_token'], 'tools/list')->assertOk();
    }

    #[TestWith([[], []])]
    #[TestWith([['messages' => '0'], []])]
    #[TestWith([['messages' => '1'], ['list-conversations', 'mark-direct-messages-read', 'read-direct-message-images', 'read-direct-messages', 'send-direct-message']])]
    public function test_the_persons_messages_are_reached_only_when_they_say_so(array $choice, array $tools): void
    {
        $tokens = $this->connect(Member::factory()->create(), ['actor' => 'self', ...$choice]);

        $offered = collect($this->rpc($tokens['access_token'], 'tools/list')->json('result.tools'))->pluck('name');
        $this->assertContains('list-talk-rooms', $offered);
        $this->assertEqualsCanonicalizing($tools, $offered->filter(fn (string $name): bool => str_contains($name, 'direct-message') || str_contains($name, 'conversation'))->values()->all());
    }

    public function test_an_ai_account_can_be_connected_for_the_settings_alone(): void
    {
        $viewer = $this->createAdmin();
        $aiAccount = Member::factory()->aiAccount($viewer)->create();

        // read_only from a form without scripts, where both boxes are there to tick.
        $tokens = $this->connect($viewer, ['actor' => 'ai:'.$aiAccount->getKey(), 'settings_only' => '1', 'read_only' => '1']);
        $this->assertEqualsCanonicalizing(['mcp:use', McpAbilities::SETTINGS, McpAbilities::WRITE], Passport::token()->newQuery()->sole()->scopes);

        $renewed = $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $tokens['client_id'], 'refresh_token' => $tokens['refresh_token'], 'scope' => 'mcp:use mcp:read'])->assertOk()->json();
        $this->rpc($renewed['access_token'], 'tools/list')->assertSee('"name":"list-settings"', false)->assertDontSee('"name":"list-diaries"', false);

        $this->freshRequestState();
        $this->actingAs($viewer, 'member')->get('/member/config')->assertInertia(fn ($page) => $page
            ->where('form.connections.items.0.settingsOnly', true)->where('form.connections.items.0.older', false)->where('form.connections.items.0.readOnly', false));
        config(['openpne.surface_mode' => 'classic_only']);
        $this->get('/member/config?category=ai')->assertSee('Site settings only');
    }

    public function test_connecting_again_for_the_settings_alone_ends_what_the_app_subscribed_to(): void
    {
        $viewer = Member::factory()->create();
        [$ai, $other] = Member::factory()->aiAccount($viewer)->count(2)->create()->all();
        $client = $this->connect($viewer, ['actor' => 'ai:'.$ai->getKey()])['client_id'];
        foreach ([[$ai, $client], [$ai, 'another-app'], [$other, $client]] as $i => [$member, $app]) {
            AiCallDestination::create(['member_id' => $member->getKey(), 'kind' => DestinationKind::Subscription, 'url' => "https://bot.example.net/{$i}", 'secret' => CallSender::newSecret()])
                ->forceFill(['credential' => CallCredential::ofClient($app), 'expires_at' => now()->addDays(7)])->save();
        }
        $again = function (array $choice) use ($viewer, $ai, $client): void {
            $this->freshRequestState();
            Auth::shouldUse('member');
            $this->logInMember($viewer);
            $this->consent($viewer, $this->authorizeUrl($client, $this->pkce()[1]), ['actor' => 'ai:'.$ai->getKey(), ...$choice]);
        };

        $again([]);
        $this->assertDatabaseCount('ai_call_destinations', 3);
        $again(['settings_only' => '1']);
        $this->assertSame(['https://bot.example.net/1', 'https://bot.example.net/2'], AiCallDestination::query()->orderBy('id')->get()->pluck('url')->all());
    }

    public function test_a_person_is_not_connected_for_the_settings_alone(): void
    {
        $viewer = $this->createAdmin();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();

        $this->consent($viewer, $this->authorizeUrl($client['client_id'], $challenge), ['actor' => 'self', 'settings_only' => '1'])->assertSessionHasErrors('settings_only');
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    public function test_the_settings_alone_are_offered_to_whom_they_concern(): void
    {
        $offered = function (Member $viewer): bool {
            $client = $this->registerClient();
            [, $challenge] = $this->pkce();

            return $this->logInMember($viewer)->get($this->authorizeUrl($client['client_id'], $challenge))->assertOk()->inertiaPage()['props']['offersSettingsOnly'];
        };
        $member = Member::factory()->create();
        $this->assertFalse($offered($member));
        Member::factory()->aiAccount($member)->create()->forceFill(['proposes_settings_since' => now()])->save();
        $this->assertTrue($offered($member));
        $this->assertTrue($offered($this->createAdmin()));
    }

    public function test_an_ai_account_has_its_own_messages_without_being_asked(): void
    {
        $viewer = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($viewer)->create();

        $this->connect($viewer, ['actor' => 'ai:'.$aiAccount->getKey()]);

        $this->assertContains(McpAbilities::MESSAGES, Passport::token()->newQuery()->sole()->scopes);
    }

    public function test_read_only_drops_the_write_scope_whatever_the_client_asked_for(): void
    {
        $viewer = Member::factory()->create();

        $tokens = $this->connect($viewer, ['actor' => 'self', 'read_only' => '1'], scope: 'mcp:use mcp:write');

        $this->assertEqualsCanonicalizing(['mcp:use', McpAbilities::READ, McpAbilities::MEMBER], Passport::token()->newQuery()->sole()->scopes);
        $this->callTool($tokens['access_token'], 'mark-talk-read', ['group_id' => 1, 'message_id' => 1])
            ->assertOk()->assertSee(self::MISSING_WRITE);
    }

    public function test_someone_elses_ai_account_cannot_be_chosen(): void
    {
        $viewer = Member::factory()->create();
        $theirs = Member::factory()->aiAccount()->create();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();

        $this->consent($viewer, $this->authorizeUrl($client['client_id'], $challenge), ['actor' => 'ai:'.$theirs->getKey()])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    public function test_a_refused_creation_can_be_corrected_on_the_same_screen(): void
    {
        $this->setSnsSetting(SnsSettingKey::AiAccountLimit, 0);
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $form = $this->checkedConsent($viewer, $this->authorizeUrl($client['client_id'], $challenge));

        $this->post('/oauth/authorize', $form + ['actor' => 'new', 'name' => 'Scout'])
            ->assertRedirect(route('mcp.oauth.consent.show', ['request' => $form['request']]))
            ->assertSessionHas('error');
        $this->get(route('mcp.oauth.consent.show', ['request' => $form['request']]))
            ->assertInertia(fn ($page) => $page->where('grant.id', $form['reauth_grant']));

        // The same request and the check it passed: the viewer corrects the choice without checking again.
        $query = $this->redirectQuery($this->post('/oauth/authorize', $form + ['actor' => 'self']));
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('st4te', $query['state']);
    }

    public function test_a_consent_that_passed_the_door_before_a_password_change_persists_nothing(): void
    {
        $viewer = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($viewer)->create();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $form = $this->checkedConsent($viewer, $this->authorizeUrl($client['client_id'], $challenge));

        // The password changes after auth.session let the request in and before the rows are locked.
        $this->app->afterResolving(ConsentRequest::class, fn () => Member::whereKey($viewer->getKey())->update(['password' => bcrypt('changed-elsewhere')]));

        $this->post('/oauth/authorize', $form + ['actor' => 'ai:'.$aiAccount->getKey()])
            ->assertRedirect(route('login'));

        $this->assertSame(0, Passport::authCode()->newQuery()->count());
        $this->assertGuest('member');
    }

    public function test_approving_spends_a_check_made_for_this_request(): void
    {
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $url = $this->authorizeUrl($client['client_id'], $challenge);

        $screen = $this->screen($viewer, $url);
        $this->post('/oauth/authorize', $screen + ['actor' => 'self'])
            ->assertRedirect(route('mcp.oauth.consent.show', ['request' => $screen['request']]))
            ->assertSessionHasErrors('reauth');
        $this->assertSame(0, Passport::authCode()->newQuery()->count());

        $form = $this->checkedConsent($viewer, $url);
        $this->redirectQuery($this->post('/oauth/authorize', $form + ['actor' => 'self']));

        // The next connection is a new request, which the last one's check does not open.
        $second = $this->screen($viewer, $url);
        $this->assertNotSame($form['request'], $second['request']);
        $this->post('/oauth/authorize', $second + ['reauth_grant' => $form['reauth_grant'], 'actor' => 'self'])
            ->assertSessionHasErrors('reauth');
        $this->assertSame(1, Passport::authCode()->newQuery()->count());
    }

    public function test_a_stale_auth_token_is_refused(): void
    {
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $form = $this->checkedConsent($viewer, $this->authorizeUrl($client['client_id'], $challenge));

        $this->post('/oauth/authorize', ['auth_token' => 'not-it', 'actor' => 'self'] + $form)->assertStatus(410);
        $this->assertTrue(session()->has('authRequest'));
    }

    public function test_declining_sends_the_client_access_denied(): void
    {
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();

        $query = $this->redirectQuery($this->delete('/oauth/authorize', $this->screen($viewer, $this->authorizeUrl($client['client_id'], $challenge))));

        $this->assertSame('access_denied', $query['error']);
        $this->assertSame('st4te', $query['state']);
    }

    public function test_reconnecting_asks_again(): void
    {
        $viewer = Member::factory()->create();
        $tokens = $this->connect($viewer, ['actor' => 'self']);
        [, $challenge] = $this->pkce();

        $this->freshRequestState();
        $this->logInMember($viewer)->get($this->authorizeUrl($tokens['client_id'], $challenge))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('auth/oauth-authorize'));
    }

    #[TestWith(['&code_challenge_method=plain'])]
    #[TestWith([''])]
    public function test_a_challenge_by_another_method_than_s256_is_refused(string $method): void
    {
        $client = $this->registerClient();
        $url = str_replace('&code_challenge_method=S256', $method, $this->authorizeUrl($client['client_id'], $this->pkce()[1]));

        $this->logInMember(Member::factory()->create())->get($url)
            ->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    }

    public function test_a_refresh_rotates_the_pair_and_the_old_one_is_spent(): void
    {
        $viewer = Member::factory()->create();
        $tokens = $this->connect($viewer, ['actor' => 'self']);

        $this->freshRequestState();
        $renewed = $this->refresh($tokens['client_id'], $tokens['refresh_token'])->assertOk()->json();

        $this->assertNotSame($tokens['access_token'], $renewed['access_token']);
        $this->rpc($renewed['access_token'], 'tools/list')->assertOk();
        $this->rpc($tokens['access_token'], 'tools/list')->assertUnauthorized();

        $this->freshRequestState();
        $this->refresh($tokens['client_id'], $tokens['refresh_token'])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(1, Passport::token()->newQuery()->where('revoked', false)->count());
    }

    public function test_a_refresh_hands_out_the_grant_whatever_scope_it_names(): void
    {
        $tokens = $this->connect(Member::factory()->create(), ['actor' => 'self']);
        $granted = Passport::token()->newQuery()->sole()->scopes;
        $refreshToken = $tokens['refresh_token'];

        foreach (['mcp:use', 'mcp:use mcp:read mcp:write', 'mcp:read', 'mcp:use mcp:read mcp:write mcp:member mcp:messages'] as $scope) {
            foreach (['post', 'postJson'] as $send) {
                $this->freshRequestState();
                $renewed = $this->{$send}('/oauth/token?scope=mcp:read', ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => $tokens['client_id'], 'scope' => $scope])
                    ->assertOk()->json();
                $refreshToken = $renewed['refresh_token'];

                $this->assertEqualsCanonicalizing($granted, Passport::token()->newQuery()->where('revoked', false)->sole()->scopes);
                $this->rpc($renewed['access_token'], 'tools/list')->assertSee('"name":"post-comment"', false)->assertDontSee('"name":"read-direct-messages"', false);
            }
        }
    }

    public function test_an_older_grant_stays_one_and_keeps_the_messages_it_had(): void
    {
        $this->siteKey = true;
        $tokens = $this->connect(Member::factory()->create(), ['actor' => 'self']);
        // As it was granted before the abilities: the refresh token carries its scopes under the site's key.
        $key = (string) app(Encrypter::class)->getKey();
        $payload = json_decode(Crypto::decryptWithPassword($tokens['refresh_token'], $key), true);
        $payload['scopes'] = ['mcp:use', McpAbilities::READ, McpAbilities::WRITE];
        $older = Crypto::encryptWithPassword(json_encode($payload), $key);

        $this->freshRequestState();
        $renewed = $this->refresh($tokens['client_id'], $older)->assertOk()->json();
        $this->rpc($renewed['access_token'], 'tools/list')->assertOk()->assertSee('add-talk-reaction')->assertSee('read-direct-messages')->assertDontSee('post-comment');
    }

    public function test_registration_is_capped_per_address_before_anything_is_stored(): void
    {
        config(['openpne.throttle.oauth_register_ip' => 1]);

        $this->registerClient();
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT]])->assertStatus(429);
        $this->assertSame(1, Passport::client()->newQuery()->count());
    }

    public function test_a_code_approved_before_a_ban_is_swept_with_the_ban(): void
    {
        Member::factory()->create();
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $query = $this->redirectQuery($this->consent($viewer, $this->authorizeUrl($client['client_id'], $challenge), ['actor' => 'self']));

        app(RejectMemberLogin::class)($viewer, $this->createAdmin());

        $this->freshRequestState();
        $this->exchange($client['client_id'], $query['code'], $verifier)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, Passport::token()->newQuery()->count());
    }

    public function test_a_code_the_sweep_did_not_reach_is_still_refused_for_a_frozen_member(): void
    {
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $query = $this->redirectQuery($this->consent($viewer, $this->authorizeUrl($client['client_id'], $challenge), ['actor' => 'self']));

        // The flag alone, as a row restored from a backup would carry it.
        $viewer->forceFill(['is_login_rejected' => true])->save();

        $this->freshRequestState();
        $this->exchange($client['client_id'], $query['code'], $verifier)->assertUnauthorized()->assertJsonPath('error', 'access_denied');
        $this->assertSame(0, Passport::token()->newQuery()->count());
    }

    public function test_the_token_realm_endpoints_start_no_session_and_set_no_cookie(): void
    {
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [$verifier, $challenge] = $this->pkce();
        $query = $this->redirectQuery($this->consent($viewer, $this->authorizeUrl($client['client_id'], $challenge), ['actor' => 'self']));
        config(['session.driver' => 'database']);

        $this->freshRequestState();
        $exchange = $this->exchange($client['client_id'], $query['code'], $verifier)->assertOk();
        $this->freshRequestState();
        $register = $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT]])->assertCreated();

        $this->assertSame([], $exchange->headers->getCookies());
        $this->assertSame([], $register->headers->getCookies());
        $this->assertDatabaseCount(config('session.table'), 0);
    }

    public function test_a_second_submit_of_the_same_screen_is_a_stale_token(): void
    {
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $form = $this->checkedConsent($viewer, $this->authorizeUrl($client['client_id'], $challenge)) + ['actor' => 'new', 'name' => 'Scout'];

        $this->redirectQuery($this->post('/oauth/authorize', $form));
        $this->post('/oauth/authorize', $form)->assertStatus(410);

        $this->assertSame(1, Member::query()->where('owner_member_id', $viewer->getKey())->count());
        $this->assertSame(1, Passport::authCode()->newQuery()->count());
    }

    public function test_a_refused_bearer_points_the_client_at_the_resource_metadata(): void
    {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');

        $this->getJson('/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', url('/mcp'))
            ->assertJsonPath('authorization_servers.0', url('/'));

        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('authorization_endpoint', url('/oauth/authorize'))
            ->assertJsonPath('token_endpoint', url('/oauth/token'))
            ->assertJsonPath('registration_endpoint', url('/oauth/register'))
            ->assertJsonPath('code_challenge_methods_supported.0', 'S256');
    }

    public function test_switching_the_unit_off_closes_the_whole_surface(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, false);

        // The 401 is answered ahead of the gate and still names the metadata, which then answers 404.
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", resource_metadata="'.url('/.well-known/oauth-protected-resource/mcp').'"');
        $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
        $this->getJson('/.well-known/oauth-authorization-server')->assertNotFound();
        $this->postJson('/oauth/register', ['redirect_uris' => [self::REDIRECT]])->assertNotFound();
        $this->post('/oauth/token', ['grant_type' => 'refresh_token'])->assertNotFound();
        $this->actingAs(Member::factory()->create(), 'member')->get('/oauth/authorize')->assertNotFound();
    }

    /** @return array{0: Member, 1: array<string, string>} a viewer with no password on the row and the approve form after a passkey check */
    private function passwordlessConsent(): array
    {
        $viewer = Member::factory()->create();
        DB::table('members')->where('id', $viewer->getKey())->update(['password' => null]);
        $viewer = $viewer->fresh();
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        $screen = $this->screen($viewer, $this->authorizeUrl($client['client_id'], $challenge));

        return [$viewer, $screen + ['reauth_grant' => $this->grantFor($viewer, ReauthPurpose::OAuthConsent, subject: $screen['request'])]];
    }

    public function test_a_viewer_without_a_password_approves_on_a_passkey_check(): void
    {
        [, $form] = $this->passwordlessConsent();

        $query = $this->redirectQuery($this->post('/oauth/authorize', $form + ['actor' => 'self']));

        $this->assertArrayHasKey('code', $query);
        $this->assertSame(1, Passport::authCode()->newQuery()->count());
    }

    public function test_a_consent_that_passed_the_door_before_a_revocation_persists_nothing_for_a_viewer_without_a_password(): void
    {
        [$viewer, $form] = $this->passwordlessConsent();
        $aiAccount = Member::factory()->aiAccount($viewer)->create();
        $this->app->afterResolving(ConsentRequest::class, fn () => Member::whereKey($viewer->getKey())->increment('session_generation'));

        $this->post('/oauth/authorize', $form + ['actor' => 'ai:'.$aiAccount->getKey()])
            ->assertRedirect(route('login'));

        $this->assertSame(0, Passport::authCode()->newQuery()->count());
        $this->assertGuest('member');
    }
}
