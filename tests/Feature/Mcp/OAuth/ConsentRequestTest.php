<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\OAuth;

use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\AiAccount\Actions\BindConsentActor;
use App\Features\AiAccount\Exceptions\AiAccountActionException;
use App\Features\AiAccount\Exceptions\AiAccountActionFailure;
use App\Http\Middleware\HandleInertiaRequests;
use App\Mcp\OAuth\ConsentRequests;
use App\Models\Member;
use App\Models\OAuthConsentRequest;
use App\Models\ReauthGrant;
use App\Support\SnsSettingKey;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Webauthn\PublicKeyCredential;

class ConsentRequestTest extends OAuthTestCase
{
    use CapturesSecurityLog;

    private const STALE = 'This connection request has expired. Please start again from the app.';

    private const REPLACED = 'A newer connection request is open. Please continue there, or start again from the app.';

    private const ENDED = 'This connection request has already ended.';

    private string $url;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $client = $this->registerClient();
        [, $challenge] = $this->pkce();
        // Every authorize in a test sends the same parameters, so two requests differ only in what the server made.
        $this->url = $this->authorizeUrl($client['client_id'], $challenge);
    }

    /** @param  array{auth_token: string, request: string}  $screen */
    private function check(array $screen): TestResponse
    {
        return $this->postJson('/member/reauth/oauth-consent', ['current_password' => 'password', 'subject' => $screen['request'], 'auth_token' => $screen['auth_token']]);
    }

    private function show(string $request): TestResponse
    {
        return $this->get(route('mcp.oauth.consent.show', ['request' => $request]));
    }

    private function assertEndedPage(TestResponse $response, string $message): void
    {
        $response->assertStatus(410)->assertInertia(fn ($page) => $page->component('auth/oauth-ended')->where('message', $message));
    }

    private function passkeyFor(Member $member): FakeAuthenticator
    {
        $authenticator = FakeAuthenticator::forApp();
        $options = app(GenerateRegistrationOptions::class)($member);
        $credential = WebAuthn::fromJson(json_encode($authenticator->attest(WebAuthn::toBrowserArray($options))), PublicKeyCredential::class);
        app(StorePasskey::class)($member, 'phone', $credential, $options);

        return $authenticator;
    }

    /** @param  array{auth_token: string, request: string}  $screen */
    private function passkeyOptions(array $screen): TestResponse
    {
        return $this->getJson(
            '/member/reauth/passkey/options?'.http_build_query(['purpose' => 'oauth-consent', 'subject' => $screen['request']]),
            ['X-Consent-Token' => $screen['auth_token']],
        );
    }

    public function test_each_authorize_opens_its_own_request_and_only_the_newest_holds_the_session(): void
    {
        $viewer = Member::factory()->create();
        $first = $this->screen($viewer, $this->url);
        $second = $this->screen($viewer, $this->url);

        $this->assertNotSame($first['request'], $second['request']);
        $this->assertSame([$second['request']], OAuthConsentRequest::pluck('id')->all());
        $this->show($second['request'])->assertOk()
            ->assertInertia(fn ($page) => $page->where('consentRequest', $second['request'])->where('authToken', $second['auth_token']));
        $this->assertEndedPage($this->show($first['request']), self::REPLACED);
        $this->check($first)->assertStatus(409);
        // Once the newer one is answered there is no tab to go back to.
        $this->delete('/oauth/authorize', $second);
        $this->assertEndedPage($this->show($first['request']), self::STALE);
    }

    /** @param array<string, string> $headers */
    #[TestWith([['Sec-Fetch-Dest' => 'image', 'Accept' => 'text/html']])]
    #[TestWith([['Sec-Fetch-Dest' => 'style']])]
    #[TestWith([['Sec-Fetch-Dest' => 'font']])]
    #[TestWith([['Sec-Fetch-Dest' => 'iframe']])]
    #[TestWith([['Sec-Fetch-Dest' => 'empty']])]
    #[TestWith([['Accept' => 'image/avif,image/webp,*/*;q=0.8']])]
    #[TestWith([['Accept' => 'text/css,*/*;q=0.1']])]
    #[TestWith([['Accept' => '*/*']])]
    public function test_a_part_of_a_page_opens_no_request(array $headers): void
    {
        $this->withHeaders($headers)->get($this->url)->assertForbidden()->assertSessionMissing('url.intended');

        $this->actingAs(Member::factory()->create(), 'member');
        foreach ([$this->url, str_replace('mcp%3Ause', 'unknown', $this->url)] as $url) {
            $this->withHeaders($headers)->get($url)->assertForbidden();
        }
        $this->assertDatabaseCount('oauth_consent_requests', 0);
    }

    public function test_a_part_of_a_page_leaves_the_open_request_as_it_was(): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);

        $this->actingAs($viewer, 'member')->withHeaders(['Sec-Fetch-Dest' => 'image'])->get($this->url)->assertForbidden();

        $this->assertSame([$screen['request']], OAuthConsentRequest::pluck('id')->all());
        $this->withHeaders(['Sec-Fetch-Dest' => 'document']);
        $this->show($screen['request'])->assertOk()
            ->assertInertia(fn ($page) => $page->where('consentRequest', $screen['request'])->where('authToken', $screen['auth_token']));
        $this->check($screen)->assertCreated();
    }

    /** @param array<string, string> $headers */
    #[TestWith([['Sec-Fetch-Dest' => 'document', 'Accept' => '*/*']])]
    #[TestWith([['Sec-Fetch-Dest' => 'empty', 'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']])]
    #[TestWith([['Accept' => 'text/html, application/xhtml+xml', 'X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']])]
    #[TestWith([['Accept' => 'text/html, application/xhtml+xml, image/jxr, */*']])]
    #[TestWith([['Accept' => '']])]
    public function test_a_page_a_person_opens_is_answered_with_or_without_fetch_metadata(array $headers): void
    {
        // Where the frontend is built, a visit without its version is told to load the page again.
        $headers += isset($headers['X-Inertia']) ? ['X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())] : [];
        $this->actingAs(Member::factory()->create(), 'member')->withHeaders($headers)
            ->get(str_replace('mcp%3Ause', 'unknown', $this->url))
            ->assertRedirectContains('error=invalid_scope');
    }

    public function test_a_session_written_back_after_a_newer_authorize_reopens_nothing(): void
    {
        $viewer = Member::factory()->create();
        $authenticator = $this->passkeyFor($viewer);
        $first = $this->screen($viewer, $this->url);
        $options = $this->passkeyOptions($first)->assertOk()->json('options');
        $grant = $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertCreated()->json('grant');
        $ceremony = $this->passkeyOptions($first)->assertOk()->json('options');
        $written = session()->all();
        $this->screen($viewer, $this->url);

        // A request that read the session before the second authorize saves it after.
        session()->flush();
        session()->put($written);

        $this->assertEndedPage($this->show($first['request']), self::STALE);
        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($ceremony)])->assertStatus(409);
        $this->passkeyOptions($first)->assertStatus(409);
        $this->assertEndedPage($this->post('/oauth/authorize', $first + ['reauth_grant' => $grant, 'actor' => 'self']), self::STALE);
        $this->assertEndedPage($this->delete('/oauth/authorize', $first), self::STALE);
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    public function test_another_login_of_the_member_neither_closes_nor_outranks_this_logins_request(): void
    {
        $viewer = Member::factory()->create();
        $mine = $this->screen($viewer, $this->url);
        $snapshot = session()->all();
        $this->flushSession();
        $this->travel(1)->seconds();
        $this->logInMember($viewer);
        $this->screen($viewer, $this->url);

        session()->flush();
        session()->put($snapshot);

        $this->show($mine['request'])->assertOk()->assertInertia(fn ($page) => $page->where('consentRequest', $mine['request']));
        $this->check($mine)->assertCreated();
    }

    public function test_a_session_request_other_than_the_rows_opens_nothing(): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);
        // The same token beside another request: the two are only ever written together.
        $other = ConsentRequests::sessionRequest(app('session.store'));
        $other?->setState('another');
        session()->put('authRequest', serialize($other));

        $this->assertEndedPage($this->show($screen['request']), self::STALE);
        $this->check($screen)->assertStatus(409);
    }

    public function test_a_lapsed_request_written_back_after_a_newer_authorize_is_not_declined(): void
    {
        $this->stayWithinTheDay();
        $viewer = Member::factory()->create();
        $first = $this->screen($viewer, $this->url);
        $written = session()->all();
        $this->travel(ConsentRequests::SECONDS + 1)->seconds();
        $this->screen($viewer, $this->url);
        session()->flush();
        session()->put($written);

        $this->assertEndedPage($this->delete('/oauth/authorize', $first), self::STALE);
        $this->assertNull(OAuthConsentRequest::findOrFail($first['request'])->outcome);
    }

    /** @return array<string, array{string}> */
    public static function consentPaths(): array
    {
        return ['authorize' => ['authorize'], 'redisplay' => ['show'], 'passkey options' => ['options'], 'deny' => ['deny']];
    }

    #[DataProvider('consentPaths')]
    public function test_a_login_ended_while_its_session_lives_on_answers_nothing_and_signs_in_again(string $path): void
    {
        $viewer = Member::factory()->create();
        $this->passkeyFor($viewer);
        $screen = $this->screen($viewer, $this->url);
        $session = app('session.store');
        // What a logout records, with the session kept as a write-back from before the logout keeps it.
        ReauthLogin::end($viewer->getKey(), (string) ReauthLogin::identifier($session), $session->get(Auth::guard('member')->signedInAtKey()));

        match ($path) {
            'authorize' => $this->get($this->url)->assertRedirect(route('login')),
            'show' => $this->show($screen['request'])->assertRedirect(route('login')),
            'options' => $this->passkeyOptions($screen)->assertUnauthorized()->assertJsonPath('reason', 'relogin'),
            'deny' => $this->delete('/oauth/authorize', $screen)->assertRedirect(route('login')),
        };

        $this->assertGuest('member');
        $this->assertSame([$screen['request']], OAuthConsentRequest::pluck('id')->all());
        $this->assertNull(OAuthConsentRequest::findOrFail($screen['request'])->outcome);
    }

    public function test_swapping_the_id_and_token_of_two_requests_opens_neither(): void
    {
        $viewer = Member::factory()->create();
        $first = $this->screen($viewer, $this->url);
        $second = $this->screen($viewer, $this->url);
        $swapped = ['request' => $first['request'], 'auth_token' => $second['auth_token']];
        $reversed = ['request' => $second['request'], 'auth_token' => $first['auth_token']];

        $this->check($swapped)->assertStatus(409);
        $this->check($reversed)->assertStatus(409);
        $grant = $this->check($second)->assertCreated()->json('grant');
        $this->assertEndedPage($this->post('/oauth/authorize', $swapped + ['reauth_grant' => $grant, 'actor' => 'self']), self::REPLACED);
        $this->assertEndedPage($this->delete('/oauth/authorize', $swapped), self::REPLACED);
        $this->assertEndedPage($this->post('/oauth/authorize', $reversed + ['reauth_grant' => $grant, 'actor' => 'self']), self::STALE);
        $this->assertEndedPage($this->delete('/oauth/authorize', $reversed), self::STALE);

        $this->assertNull(OAuthConsentRequest::findOrFail($second['request'])->ended_at);
        $this->assertArrayHasKey('code', $this->redirectQuery($this->post('/oauth/authorize', $second + ['reauth_grant' => $grant, 'actor' => 'self'])));
    }

    public function test_swapping_the_id_and_token_of_two_requests_starts_no_passkey_ceremony(): void
    {
        $viewer = Member::factory()->create();
        $this->passkeyFor($viewer);
        $first = $this->screen($viewer, $this->url);
        $second = $this->screen($viewer, $this->url);

        $this->passkeyOptions(['request' => $first['request'], 'auth_token' => $second['auth_token']])->assertStatus(409);
        $this->passkeyOptions(['request' => $second['request'], 'auth_token' => $first['auth_token']])->assertStatus(409);
        $this->passkeyOptions($second)->assertOk();
    }

    public function test_a_request_opened_under_another_login_is_refused(): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);
        session()->put(Auth::guard('member')->loginKeyName(), bin2hex(random_bytes(16)));

        $this->assertEndedPage($this->show($screen['request']), self::STALE);
        $this->check($screen)->assertStatus(409);
    }

    public function test_after_expiry_or_prune_nothing_opens_the_request(): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);
        $this->travel(ConsentRequests::SECONDS - 60)->seconds();
        $grant = $this->check($screen)->assertCreated()->json('grant');

        // The grant still has minutes left; the request it names does not.
        $this->travel(61)->seconds();
        $this->assertEndedPage($this->show($screen['request']), self::STALE);
        $this->check($screen)->assertStatus(409);
        $this->assertEndedPage($this->post('/oauth/authorize', $screen + ['reauth_grant' => $grant, 'actor' => 'self']), self::STALE);
        $this->assertNull(ReauthGrant::findOrFail($grant)->used_at);

        $this->artisan('model:prune', ['--model' => [OAuthConsentRequest::class]])->assertSuccessful();
        $this->assertSame(0, OAuthConsentRequest::count());
        $this->assertEndedPage($this->show($screen['request']), self::STALE);
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    public function test_a_lapsed_request_can_still_be_declined(): void
    {
        $this->stayWithinTheDay();
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);
        $this->travel(ConsentRequests::SECONDS + 1)->seconds();

        $query = $this->redirectQuery($this->delete('/oauth/authorize', $screen));

        $this->assertSame('access_denied', $query['error']);
        $this->assertSame('st4te', $query['state']);
        $this->assertSame('denied', OAuthConsentRequest::findOrFail($screen['request'])->outcome);
    }

    public function test_a_deny_that_meets_an_ended_request_says_so_and_sends_the_client_nothing(): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);
        // An approve in another request committed first, before this session learned of it.
        OAuthConsentRequest::whereKey($screen['request'])->update(['ended_at' => now()->getTimestamp(), 'outcome' => 'approved']);

        $this->assertEndedPage($this->delete('/oauth/authorize', $screen), self::ENDED);
        $this->assertSame('approved', OAuthConsentRequest::findOrFail($screen['request'])->outcome);
    }

    /** @return array<string, array{string}> */
    public static function answers(): array
    {
        return ['approve' => ['approve'], 'deny' => ['deny']];
    }

    #[DataProvider('answers')]
    public function test_an_answer_whose_request_is_gone_starts_again_and_never_tells_the_client_access_denied(string $answer): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);
        $grant = $this->check($screen)->assertCreated()->json('grant');
        OAuthConsentRequest::query()->delete();

        $response = $answer === 'approve'
            ? $this->post('/oauth/authorize', $screen + ['reauth_grant' => $grant, 'actor' => 'self'])
            : $this->delete('/oauth/authorize', $screen);

        $this->assertEndedPage($response, self::STALE);
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    public function test_a_deny_ends_the_request_and_revokes_its_open_check(): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);
        $grant = $this->check($screen)->assertCreated()->json('grant');

        $this->assertSame('access_denied', $this->redirectQuery($this->delete('/oauth/authorize', $screen))['error']);

        $this->assertNotNull(ReauthGrant::findOrFail($grant)->revoked_at);
        $this->assertEndedPage($this->show($screen['request']), self::STALE);
        $this->assertEndedPage($this->post('/oauth/authorize', $screen + ['reauth_grant' => $grant, 'actor' => 'self']), self::STALE);
        $this->assertSame(0, Passport::authCode()->newQuery()->count());
    }

    public function test_a_deny_after_the_passkey_options_refuses_the_late_check(): void
    {
        $viewer = Member::factory()->create();
        $authenticator = $this->passkeyFor($viewer);
        $screen = $this->screen($viewer, $this->url);
        $options = $this->passkeyOptions($screen)->assertOk()->json('options');

        $this->redirectQuery($this->delete('/oauth/authorize', $screen));

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertStatus(409);
        $this->assertSame(0, ReauthGrant::count());
    }

    public function test_a_passkey_check_begun_for_one_tab_is_not_bound_to_the_next_tabs_request(): void
    {
        $viewer = Member::factory()->create();
        $authenticator = $this->passkeyFor($viewer);
        $first = $this->screen($viewer, $this->url);
        $options = $this->passkeyOptions($first)->assertOk()->json('options');
        $this->screen($viewer, $this->url);

        $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertStatus(409);
        $this->assertSame(0, ReauthGrant::count());
    }

    public function test_a_passkey_check_binds_the_request_it_was_begun_for(): void
    {
        $viewer = Member::factory()->create();
        $authenticator = $this->passkeyFor($viewer);
        $screen = $this->screen($viewer, $this->url);
        $options = $this->passkeyOptions($screen)->assertOk()->json('options');

        $grant = $this->postJson('/member/reauth/passkey', ['credential' => $authenticator->assert($options)])->assertCreated()->json('grant');

        $this->assertArrayHasKey('code', $this->redirectQuery($this->post('/oauth/authorize', $screen + ['reauth_grant' => $grant, 'actor' => 'self'])));
    }

    public function test_a_refused_claim_leaves_the_request_open(): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, $this->url);

        $this->post('/oauth/authorize', $screen + ['reauth_grant' => str_repeat('0', 40), 'actor' => 'self'])
            ->assertRedirect(route('mcp.oauth.consent.show', ['request' => $screen['request']]))
            ->assertSessionHasErrors('reauth')
            ->assertSessionHasInput('actor', 'self');

        $this->assertNull(OAuthConsentRequest::findOrFail($screen['request'])->ended_at);
        $grant = $this->check($screen)->assertCreated()->json('grant');
        $this->assertArrayHasKey('code', $this->redirectQuery($this->post('/oauth/authorize', $screen + ['reauth_grant' => $grant, 'actor' => 'self'])));
    }

    public function test_a_check_refused_because_the_sign_in_methods_changed_is_asked_for_again(): void
    {
        $viewer = Member::factory()->create();
        $form = $this->checkedConsent($viewer, $this->url);
        $this->passkeyFor($viewer);

        $this->post('/oauth/authorize', $form + ['actor' => 'self'])
            ->assertRedirect(route('mcp.oauth.consent.show', ['request' => $form['request']]))
            ->assertSessionHasErrors('reauth');

        $this->show($form['request'])->assertOk()->assertInertia(fn ($page) => $page->where('grant', null));
    }

    public function test_a_deny_revokes_no_check_of_another_request(): void
    {
        $viewer = Member::factory()->create();
        $grant = $this->check($this->screen($viewer, $this->url))->assertCreated()->json('grant');

        $this->redirectQuery($this->delete('/oauth/authorize', $this->screen($viewer, $this->url)));

        $this->assertNull(ReauthGrant::findOrFail($grant)->revoked_at);
    }

    public function test_an_answer_naming_no_request_gets_the_restart_page(): void
    {
        $viewer = Member::factory()->create();
        $form = $this->checkedConsent($viewer, $this->url);
        unset($form['request']);

        $this->assertEndedPage($this->post('/oauth/authorize', $form + ['actor' => 'self']), self::STALE);
    }

    public function test_the_consent_check_admits_only_a_request_id_shape(): void
    {
        $viewer = Member::factory()->create();

        $this->assertTrue(ReauthPurpose::OAuthConsent->admits($viewer, str_repeat('a', 40)));
        $this->assertFalse(ReauthPurpose::OAuthConsent->admits($viewer, str_repeat('g', 40)));
    }

    public function test_opening_the_screen_is_limited_per_member(): void
    {
        $viewer = Member::factory()->create();
        $this->logInMember($viewer);

        for ($i = 0; $i < 20; $i++) {
            $this->get($this->url)->assertOk();
        }

        $this->get($this->url)->assertStatus(429);
    }

    public function test_after_a_name_error_the_same_check_still_approves(): void
    {
        $viewer = Member::factory()->create();
        $form = $this->checkedConsent($viewer, $this->url);

        $this->post('/oauth/authorize', $form + ['actor' => 'new', 'name' => '', 'read_only' => '1'])
            ->assertRedirect(route('mcp.oauth.consent.show', ['request' => $form['request']]))
            ->assertSessionHasErrors('name');

        $this->show($form['request'])->assertOk()->assertInertia(fn ($page) => $page
            ->where('grant.id', $form['reauth_grant'])
            ->where('choice', ['actor' => 'new', 'name' => '', 'readOnly' => true, 'messages' => false, 'settingsOnly' => false]));
        $this->assertArrayHasKey('code', $this->redirectQuery($this->post('/oauth/authorize', $form + ['actor' => 'new', 'name' => 'Scout'])));
    }

    public function test_a_rolled_back_creation_logs_nothing(): void
    {
        $viewer = Member::factory()->create();
        $form = $this->checkedConsent($viewer, $this->url);
        $this->captureSecurityLog();
        $this->app->bind(BindConsentActor::class, fn () => new class extends BindConsentActor
        {
            public function __invoke(Member $viewer, string|int $actor): Member
            {
                throw new AiAccountActionException(AiAccountActionFailure::MemberGone);
            }
        });

        $this->post('/oauth/authorize', $form + ['actor' => 'new', 'name' => 'Scout'])->assertSessionHas('error')->assertSessionHasInput('name', 'Scout');

        $this->assertSame(0, Member::query()->where('owner_member_id', $viewer->getKey())->count());
        $this->assertSame([], $this->securityRecords('ai_account.created'));
        $this->assertNull(OAuthConsentRequest::findOrFail($form['request'])->ended_at);
        $this->assertNull(ReauthGrant::findOrFail($form['reauth_grant'])->used_at);
    }

    public function test_a_login_from_before_grants_signs_in_again_and_returns_to_authorize(): void
    {
        $viewer = Member::factory()->create();

        // actingAs names no login identifier, as a session from before grants does not.
        $this->actingAs($viewer, 'member')->get($this->url)->assertRedirect(route('login'));

        $this->assertGuest('member');
        $this->assertStringStartsWith(url('/oauth/authorize?'), (string) session('url.intended'));
        $this->assertSame(0, OAuthConsentRequest::count());
        $this->logInMember($viewer)->get((string) session('url.intended'))->assertOk();
        $this->assertSame(1, OAuthConsentRequest::count());
    }

    public function test_connecting_twice_in_a_row_meets_no_limiter_on_approve_or_deny(): void
    {
        $viewer = Member::factory()->create();

        foreach ([1, 2] as $_) {
            $this->redirectQuery($this->post('/oauth/authorize', $this->checkedConsent($viewer, $this->url) + ['actor' => 'self']));
        }
        $this->assertSame('access_denied', $this->redirectQuery($this->delete('/oauth/authorize', $this->screen($viewer, $this->url)))['error']);

        $authorize = Route::getRoutes()->getByName('passport.authorizations.authorize')->gatherMiddleware();
        $this->assertContains('throttle:oauth-authorize', $authorize);
        $this->assertNotContains('throttle:ai-manage', $authorize);
    }

    public function test_the_redisplay_names_the_host_the_code_goes_to_when_the_client_left_the_redirect_out(): void
    {
        $viewer = Member::factory()->create();
        $screen = $this->screen($viewer, preg_replace('/&redirect_uri=[^&]*/', '', $this->url));

        $this->show($screen['request'])->assertOk()->assertInertia(fn ($page) => $page->where('client.host', 'client.example'));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function approvals(): array
    {
        return [
            'as the viewer' => ['self', ['members']],
            'as a new AI account' => ['new', ['sns_settings', 'members']],
        ];
    }

    /** @param  list<string>  $locks */
    #[DataProvider('approvals')]
    public function test_the_approve_transaction_takes_its_locks_before_any_other_read(string $actor, array $locks): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite compiles no FOR UPDATE.');
        }
        $viewer = Member::factory()->create();
        $form = $this->checkedConsent($viewer, $this->url) + ['actor' => $actor, 'name' => 'Scout'];

        $baseline = DB::transactionLevel();
        $statements = [];
        Event::listen(TransactionBeginning::class, function () use ($baseline, &$statements): void {
            if (DB::transactionLevel() === $baseline + 1) {
                $statements = [];
            }
        });
        DB::beforeExecuting(function (string $sql) use ($baseline, &$statements): void {
            if (DB::transactionLevel() > $baseline) {
                $statements[] = $sql;
            }
        });
        $this->redirectQuery($this->post('/oauth/authorize', $form));

        foreach ($locks as $i => $table) {
            $this->assertMatchesRegularExpression('/^select .* from [`"]'.$table.'[`"] where .* for update$/i', $statements[$i]);
        }
    }
}
