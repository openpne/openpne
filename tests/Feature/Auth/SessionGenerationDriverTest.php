<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\SessionRevocation;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\ForceDisableMemberMfa;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Files\ImageFastPath;
use App\Http\Middleware\PreventRequestForgery;
use App\Models\Member;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Each device is a cookie jar sent through the real session middleware, with the request state reset
 * in between; `actingAs` would skip the guard's read of the session altogether.
 */
class SessionGenerationDriverTest extends TestCase
{
    use RefreshDatabase;

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->scratch = storage_path('framework/testing/session-generation-'.getmypid());
        File::ensureDirectoryExists($this->scratch.'/files');
        File::ensureDirectoryExists($this->scratch.'/cache');

        Route::middleware('web')->get('/_probe/me', fn () => (string) (Auth::guard('member')->id() ?? 'guest'));
        Route::middleware('web')->post('/_probe/revoke-keeping-this-device', function () {
            DB::transaction(fn () => SessionRevocation::revokeMember(
                Member::whereKey(Auth::guard('member')->id())->lockForUpdate()->firstOrFail(),
                request()->session(),
            ));

            return 'ok';
        });
        Route::middleware('web')->post('/_probe/mark', fn () => tap('ok', fn () => session(['probe.mark' => true])));
        Route::middleware('web')->get('/_probe/mark', fn () => session()->has('probe.mark') ? 'marked' : 'clean');
        Route::middleware('web')->post('/_probe/forget-generation', fn () => tap('ok', fn () => session()->forget(Auth::guard('member')->generationKey())));
        Route::middleware('web')->post('/_probe/forget-credential-marks', fn () => tap('ok', fn () => session()->forget([Auth::guard('member')->generationKey(), 'password_hash_member'])));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function drivers(): array
    {
        return ['database' => ['database'], 'file' => ['file'], 'cookie' => ['cookie'], 'cache' => ['cache']];
    }

    /** `cache` stands in for redis, memcached and dynamodb, which share CacheBasedSessionHandler. */
    private function useDriver(string $driver): void
    {
        if ($driver === 'cache') {
            config(['cache.stores.session_generation' => ['driver' => 'file', 'path' => $this->scratch.'/cache']]);
            Session::extend('generation-cache', fn ($app) => new CacheBasedSessionHandler(Cache::store('session_generation'), (int) config('session.lifetime')));
            $driver = 'generation-cache';
        }

        config(['session.driver' => $driver, 'session.files' => $this->scratch.'/files']);
        $this->freshRequestState();
    }

    /** @param array<string, string> $jar */
    private function send(array &$jar, string $method, string $uri, array $data = [], array $server = []): TestResponse
    {
        $this->freshRequestState();
        // The database handler writes `user_id` from this singleton, which would keep an earlier request's guard.
        $this->app->forgetInstance('auth.driver');
        $plain = [ImageFastPath::COOKIE, ImageFastPath::SECURE_COOKIE];
        $cookies = [];
        foreach ($jar as $name => $value) {
            $cookies[$name] = in_array($name, $plain, true)
                ? $value
                : encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).$value, false);
        }

        $response = $this->call($method, $uri, $data, $cookies, [], $server);

        foreach ($response->headers->getCookies() as $cookie) {
            $name = $cookie->getName();
            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < time()) {
                unset($jar[$name]);

                continue;
            }
            $jar[$name] = in_array($name, $plain, true) ? (string) $cookie->getValue() : (string) $response->getCookie($name)->getValue();
        }

        return $response;
    }

    /** @return array<string, string> */
    private function signIn(Member $member): array
    {
        $jar = [];
        $this->send($jar, 'GET', '/login');
        $this->send($jar, 'POST', '/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect();
        $this->assertSame((string) $member->getKey(), $this->me($jar));

        return $jar;
    }

    /** @param array<string, string> $jar */
    private function passwordChangeGrant(array &$jar): string
    {
        return (string) $this->send($jar, 'POST', '/member/reauth/password-change', ['current_password' => 'password'], ['HTTP_ACCEPT' => 'application/json'])
            ->assertCreated()->json('grant');
    }

    /** @param array<string, string> $jar */
    private function me(array &$jar): string
    {
        return (string) $this->send($jar, 'GET', '/_probe/me')->assertOk()->getContent();
    }

    private function revokeAll(Member $member): void
    {
        app(ForceDisableMemberMfa::class)($member);
    }

    #[DataProvider('drivers')]
    public function test_a_ban_ends_every_session_and_lifting_it_brings_none_back(string $driver): void
    {
        $this->useDriver($driver);
        $admin = Member::factory()->create();
        $member = Member::factory()->create();
        $probed = $this->signIn($member);
        $unsent = $this->signIn($member);

        app(RejectMemberLogin::class)($member, $admin);
        $this->assertSame('guest', $this->me($probed));

        // Unsent during the ban: only the raised generation, not the per-request ban check, keeps it out.
        app(AllowMemberLogin::class)($member->fresh(), $admin);
        $this->assertSame('guest', $this->me($unsent));
    }

    #[DataProvider('drivers')]
    public function test_revoking_every_session_ends_them_on_the_next_request(string $driver): void
    {
        $this->useDriver($driver);
        $member = Member::factory()->create();
        $one = $this->signIn($member);
        $two = $this->signIn($member);

        $this->revokeAll($member);

        $this->assertSame('guest', $this->me($one));
        $this->assertSame('guest', $this->me($two));
    }

    #[DataProvider('drivers')]
    public function test_a_revocation_keeping_this_device_ends_the_others(string $driver): void
    {
        $this->useDriver($driver);
        $member = Member::factory()->create();
        $this_ = $this->signIn($member);
        $copy = $this_;
        $other = $this->signIn($member);

        $this->send($this_, 'POST', '/_probe/revoke-keeping-this-device')->assertOk();

        $this->assertSame((string) $member->getKey(), $this->me($this_));
        $this->assertSame('guest', $this->me($other));
        // A copy of a cookie session carries the old value; elsewhere it is this device's own session.
        $this->assertSame($driver === 'cookie' ? 'guest' : (string) $member->getKey(), $this->me($copy));
    }

    /** The request had read the session before the logout, and saves what it read after it. */
    #[DataProvider('drivers')]
    public function test_a_request_under_way_does_not_bring_a_logged_out_session_back(string $driver): void
    {
        $this->useDriver($driver);
        $member = Member::factory()->create();
        $jar = $this->signIn($member);
        $underWay = $jar;
        $handler = Session::driver()->getHandler();
        $id = $jar[config('session.cookie')];
        $read = $driver === 'cookie' ? '' : (string) $handler->read($id);

        $this->send($jar, 'POST', '/logout')->assertRedirect();
        if ($driver !== 'cookie') {
            $this->assertNotSame('', $read);
            $handler->write($id, $read);
        }

        $this->assertSame('guest', $this->me($underWay));
        $this->signIn($member);
    }

    /** An identity check moves the session to a new id, which the database driver inserts a row for. */
    #[DataProvider('drivers')]
    public function test_a_check_under_way_does_not_bring_a_logged_out_session_back_under_a_new_id(string $driver): void
    {
        if ($driver === 'cookie') {
            $this->markTestSkipped('The cookie driver keeps the session under no id.');
        }
        $this->useDriver($driver);
        $jar = $this->signIn(Member::factory()->create());
        $read = (string) Session::driver()->getHandler()->read($jar[config('session.cookie')]);
        $moved = [...$jar, config('session.cookie') => Str::random(40)];

        $this->send($jar, 'POST', '/logout')->assertRedirect();
        $this->freshRequestState();
        Session::driver()->getHandler()->write($moved[config('session.cookie')], $read);

        $this->assertSame('guest', $this->me($moved));
    }

    public function test_the_ban_flag_alone_ends_the_session(): void
    {
        $this->useDriver('file');
        $member = Member::factory()->create();
        $jar = $this->signIn($member);

        Member::whereKey($member->getKey())->update(['is_login_rejected' => true]);

        $this->assertSame('guest', $this->me($jar));
        $this->assertSame(0, (int) $member->fresh()->session_generation);
    }

    public function test_a_session_without_a_generation_counts_as_zero(): void
    {
        $this->useDriver('file');
        $member = Member::factory()->create();
        $jar = $this->signIn($member);
        $this->send($jar, 'POST', '/_probe/forget-generation')->assertOk();

        $this->assertSame((string) $member->getKey(), $this->me($jar));

        Member::whereKey($member->getKey())->update(['session_generation' => 1]);

        $this->assertSame('guest', $this->me($jar));
    }

    public function test_a_post_that_finds_its_session_revoked_is_a_guests_not_a_419_and_keeps_nothing(): void
    {
        $this->useDriver('file');
        $member = Member::factory()->create(['locale' => 'en']);
        $jar = $this->signIn($member);
        $this->app->bind(PreventRequestForgery::class, fn (Application $app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $token = $jar[PreventRequestForgery::cookieName()];
        $this->send($jar, 'POST', '/_probe/mark', ['_token' => $token])->assertOk();

        $this->revokeAll($member);

        $this->send($jar, 'POST', '/member/config/password', ['_token' => $token])->assertRedirect('/login');
        $this->send($jar, 'POST', '/locale', ['_token' => $token, 'locale' => 'ja'])->assertRedirect();
        $this->assertSame('en', $member->fresh()->locale);
        $this->assertSame('clean', $this->send($jar, 'GET', '/_probe/mark')->getContent());
    }

    public function test_a_revoked_session_records_no_last_login(): void
    {
        $this->useDriver('file');
        $member = Member::factory()->create();
        $jar = $this->signIn($member);
        $yesterday = now()->subDay()->startOfSecond();
        Member::whereKey($member->getKey())->update(['last_login_at' => $yesterday]);

        $this->revokeAll($member);

        $this->assertSame('guest', $this->me($jar));
        $this->assertTrue($member->fresh()->last_login_at->equalTo($yesterday));
    }

    public function test_the_request_that_finds_its_session_revoked_expires_the_image_cookie(): void
    {
        $this->useDriver('file');
        $member = Member::factory()->create();
        $jar = $this->signIn($member);
        $jar[ImageFastPath::cookieName()] = str_repeat('a', 64);

        $this->revokeAll($member);

        $response = $this->send($jar, 'GET', '/_probe/me');
        $this->assertSame('guest', $response->getContent());
        $cleared = collect($response->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === ImageFastPath::cookieName());
        $this->assertNotNull($cleared);
        $this->assertLessThan(time(), $cleared->getExpiresTime());
    }

    public function test_a_password_change_signs_other_devices_out_where_auth_session_does_not_run(): void
    {
        $this->useDriver('file');
        $member = Member::factory()->create(['locale' => 'en']);
        $changer = $this->signIn($member);
        $other = $this->signIn($member);

        $this->send($changer, 'POST', '/member/config/password', [
            'reauth_grant' => $this->passwordChangeGrant($changer),
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertSessionHasNoErrors();

        $this->send($other, 'POST', '/locale', ['locale' => 'ja'])->assertRedirect();
        $this->assertSame('en', $member->fresh()->locale);
        $this->assertSame((string) $member->getKey(), $this->me($changer));
    }

    /** The check rotates the session id after its commit, and the confirm hands the kept session the new generation. */
    #[DataProvider('drivers')]
    public function test_confirming_the_authenticator_app_keeps_this_device_and_ends_the_others(string $driver): void
    {
        $this->useDriver($driver);
        $member = Member::factory()->create();
        $device = $this->signIn($member);
        $other = $this->signIn($member);
        $check = $this->send($device, 'POST', '/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'], ['HTTP_ACCEPT' => 'application/json'])
            ->assertCreated();

        $this->send($device, 'POST', '/member/config/mfa/confirm', [
            'reauth_grant' => (string) $check->json('grant'),
            'code' => app(Google2FA::class)->getCurrentOtp((string) $check->json('secret')),
        ])->assertRedirect('/member/config?category=recoveryCodes');

        $this->assertNotNull($member->fresh()->two_factor_confirmed_at);
        $this->assertSame((string) $member->getKey(), $this->me($device));
        $this->assertSame('guest', $this->me($other));
    }

    #[DataProvider('drivers')]
    public function test_removing_the_authenticator_app_keeps_this_device_and_ends_the_others(string $driver): void
    {
        $this->useDriver($driver);
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        // Both sign in before the factor goes live, so neither meets the challenge.
        $device = $this->signIn($member);
        $other = $this->signIn($member);
        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();
        $codes = $member->fresh()->recoveryCodes();

        $this->send($device, 'POST', '/member/config/mfa/disable', ['current_password' => 'password', 'recovery_code' => $codes[0]])
            ->assertRedirect('/member/config?category=mfa');

        $this->assertNull($member->fresh()->two_factor_confirmed_at);
        $this->assertSame((string) $member->getKey(), $this->me($device));
        $this->assertSame('guest', $this->me($other));
    }

    /** `auth.session` stores the hash before the Action compares it, and a missing value counts as the column's default. */
    public function test_the_first_change_from_a_session_with_neither_value_nor_hash_goes_through(): void
    {
        $this->useDriver('file');
        $member = Member::factory()->create();
        $device = $this->signIn($member);
        $grant = $this->passwordChangeGrant($device);
        $this->send($device, 'POST', '/_probe/forget-credential-marks')->assertOk();

        $this->send($device, 'POST', '/member/config/password', [
            'reauth_grant' => $grant,
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('new-secret-pass', (string) $member->fresh()->password));
        $this->assertSame((string) $member->getKey(), $this->me($device));
    }

    public function test_a_login_listener_that_reads_the_guard_keeps_the_new_login(): void
    {
        $this->useDriver('file');
        $member = Member::factory()->create();
        Member::whereKey($member->getKey())->increment('session_generation');
        Event::listen(Login::class, function (): void {
            Auth::guard('member')->id();
        });

        $this->signIn($member);
    }

    /** The database driver deletes the session, so nobody is signed in there for the guard to sign out. */
    #[DataProvider('drivers')]
    public function test_a_device_ended_from_elsewhere_is_told_once_to_clear_its_cache(string $driver): void
    {
        $this->useDriver($driver);
        $member = Member::factory()->create();
        $jar = $this->signIn($member);
        $this->send($jar, 'GET', '/_probe/me')->assertHeaderMissing('Clear-Site-Data');

        $this->revokeAll($member);
        $this->send($jar, 'GET', '/member/config')->assertRedirect('/login')->assertHeader('Clear-Site-Data', '"cache"');
        $this->send($jar, 'GET', '/login')->assertOk()->assertHeaderMissing('Clear-Site-Data');
    }

    public function test_a_file_that_a_shared_cache_may_keep_never_tells_a_browser_to_clear_its_own(): void
    {
        $this->useDriver('database');
        $jar = ['openpne-img' => 'made-up', '__Host-openpne-img' => 'made-up'];

        $this->send($jar, 'GET', '/favicon.svg')->assertOk()->assertHeaderContains('Cache-Control', 'public')->assertHeaderMissing('Clear-Site-Data');
        $this->send($jar, 'GET', '/login')->assertHeader('Clear-Site-Data', '"cache"');
    }

    public function test_each_page_of_a_member_renews_what_tells_a_lost_login(): void
    {
        config(['openpne.images.fast_path' => false]);
        $this->useDriver('database');
        $jar = $this->signIn(Member::factory()->create());
        $this->travelTo(now()->addDays(20)->startOfSecond());

        $page = $this->send($jar, 'GET', '/member/config')->assertOk();

        $renewed = collect($page->headers->getCookies())->first(fn ($cookie) => $cookie->getName() === ImageFastPath::cookieName());
        $this->assertSame(now()->addMinutes((int) config('session.member_lifetime'))->getTimestamp(), $renewed?->getExpiresTime());
    }

    public function test_a_cookie_that_another_host_of_the_site_can_plant_tells_nothing(): void
    {
        config(['session.secure' => true]);
        $this->useDriver('database');
        $jar = [ImageFastPath::COOKIE => 'planted'];

        $this->send($jar, 'GET', '/login')->assertOk()->assertHeaderMissing('Clear-Site-Data');
    }
}
