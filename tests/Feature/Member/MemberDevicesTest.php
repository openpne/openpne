<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\MemberSessions;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\SessionGuard;
use App\Auth\SessionRevocation;
use App\Features\Member\Actions\LogOutOtherDevices;
use App\Features\Notifications\Actions\RegisterPushDevice;
use App\Models\Member;
use App\Models\ReauthGrant;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Minishlink\WebPush\VAPID;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

/** Each device is a cookie jar sent through the real session middleware, as in SessionGenerationDriverTest. */
class MemberDevicesTest extends TestCase
{
    use CapturesSecurityLog;
    use FakesWebPushTransport;
    use RefreshDatabase;

    private const WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database', 'openpne.surface_mode' => 'modern_default']);
        $this->freshRequestState();
        Route::middleware('web')->get('/_probe/me', fn () => (string) (Auth::guard('member')->id() ?? 'guest'));
    }

    /** @param array<string, string> $jar */
    private function send(array &$jar, string $method, string $uri, array $data = [], array $server = []): TestResponse
    {
        $this->freshRequestState();
        $this->app->forgetInstance('auth.driver');
        $cookies = [];
        foreach ($jar as $name => $value) {
            if ($name !== 'agent') {
                $cookies[$name] = encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).$value, false);
            }
        }

        $response = $this->call($method, $uri, $data, $cookies, [], $server + ['HTTP_USER_AGENT' => $jar['agent'] ?? '']);

        foreach ($response->headers->getCookies() as $cookie) {
            if (str_ends_with($cookie->getName(), 'session')) {
                $jar[$cookie->getName()] = (string) $response->getCookie($cookie->getName())->getValue();
            }
        }

        return $response;
    }

    /** @return array<string, string> */
    private function signIn(Member $member, string $agent = self::WINDOWS): array
    {
        $jar = ['agent' => $agent];
        $this->send($jar, 'GET', '/login');
        $this->send($jar, 'POST', '/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect();
        $this->assertSame((string) $member->getKey(), $this->me($jar));

        return $jar;
    }

    /** @param array<string, string> $jar */
    private function me(array &$jar): string
    {
        return (string) $this->send($jar, 'GET', '/_probe/me')->assertOk()->getContent();
    }

    /** @param array<string, string> $jar */
    private function devices(array &$jar): ?array
    {
        $devices = null;
        $this->send($jar, 'GET', '/member/config/devices')->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$devices): void {
                $devices = $page->component('member/config/devices')->toArray()['props']['devices'];
            });

        return $devices;
    }

    /** Rewrites what the only other device's stored session holds. */
    private function rewrite(string $id, callable $change): void
    {
        $data = json_decode(base64_decode(DB::table('sessions')->where('id', $id)->value('payload')), true);
        DB::table('sessions')->where('id', $id)->update(['payload' => base64_encode(json_encode($change($data)))]);
    }

    /** @param array<string, string> $jar */
    private function sessionId(array $jar): string
    {
        return array_values(array_diff_key($jar, ['agent' => 1]))[0];
    }

    private function guard(): SessionGuard
    {
        return Auth::guard('member');
    }

    public function test_the_list_shows_this_device_first_and_only_the_members_own(): void
    {
        $member = Member::factory()->create();
        $this->travelTo('2026-12-01 09:00:00');
        $laptop = $this->signIn($member);
        $this->travelTo('2026-12-02 09:00:00');
        $phone = $this->signIn($member, self::IPHONE);
        $stranger = Member::factory()->create();
        $this->signIn($stranger);

        $devices = $this->devices($laptop);

        $this->assertSame([['Chrome (Windows)', true], ['Safari (iPhone)', false]], array_map(fn (array $d): array => [$d['name'], $d['current']], $devices));
        $this->assertSame('127.0.0.1', $devices[1]['ip']);
        $this->assertStringStartsWith('2026-12-01T09:00:00', $devices[0]['signedInAt']);
        $this->assertStringStartsWith('2026-12-02T09:00:00', $devices[1]['lastActiveAt']);
        foreach ([$laptop, $phone] as $jar) {
            $this->assertStringNotContainsString($this->sessionId($jar), (string) json_encode($devices), 'a session id left the server');
        }
    }

    public function test_logging_out_one_device_leaves_the_others(): void
    {
        $this->captureSecurityLog();
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $lost = $this->signIn($member, self::IPHONE);
        $kept = $this->signIn($member);
        $login = json_decode(base64_decode(DB::table('sessions')->where('id', $this->sessionId($lost))->value('payload')), true)[$this->guard()->loginKeyName()];
        $grant = ReauthGrant::create(['id' => 'g', 'member_id' => $member->getKey(), 'purpose' => 'withdrawal', 'factors' => 'f', 'login_key' => ReauthLogin::digest($login), 'expires_at' => now()->getTimestamp() + 60]);

        $this->send($here, 'POST', '/member/config/devices/'.ReauthLogin::digest($login).'/delete')
            ->assertRedirect('/member/config/devices')->assertSessionHas('status', __('The device has been logged out.'));

        $this->assertSame('guest', $this->me($lost));
        $this->assertSame((string) $member->getKey(), $this->me($here));
        $this->assertSame((string) $member->getKey(), $this->me($kept));
        $this->assertNotNull($grant->fresh()->revoked_at);
        $this->assertTrue(ReauthLogin::ended(ReauthLogin::digest($login)));
        $this->assertSame('device', $this->securityRecords('session.revoked')[0]['context']['scope']);

        $this->send($here, 'POST', '/member/config/devices/'.ReauthLogin::digest($login).'/delete')
            ->assertRedirect('/member/config/devices')->assertSessionHas('status', __('That device was already logged out.'));
        $this->assertCount(1, $this->securityRecords('session.revoked'));
    }

    public function test_another_members_device_and_the_one_in_use_are_out_of_reach(): void
    {
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $stranger = Member::factory()->create();
        $theirs = $this->signIn($stranger);
        $key = MemberSessions::of($stranger->fresh())[0]->key;

        $this->send($here, 'POST', "/member/config/devices/{$key}/delete")->assertRedirect();
        $this->send($here, 'POST', '/member/config/devices/'.$this->devices($here)[0]['key'].'/delete')->assertNotFound();

        $this->assertSame((string) $stranger->getKey(), $this->me($theirs));
        $this->assertSame((string) $member->getKey(), $this->me($here));
    }

    public function test_a_request_running_as_its_device_is_logged_out_does_not_bring_it_back(): void
    {
        $member = Member::factory()->create();
        $lost = $this->signIn($member);
        Route::middleware('web')->get('/_probe/slow', function () use ($member) {
            SessionRevocation::revokeLogin($member->fresh(), MemberSessions::currentKey(session()->driver()));

            return (string) Auth::guard('member')->id();
        });

        $this->assertSame((string) $member->getKey(), $this->send($lost, 'GET', '/_probe/slow')->getContent());

        $this->assertSame('guest', $this->me($lost));
        $this->assertSame([], MemberSessions::of($member->fresh()));
    }

    public function test_logging_out_the_others_keeps_this_device(): void
    {
        $this->captureSecurityLog();
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $other = $this->signIn($member, self::IPHONE);

        $this->send($here, 'POST', '/member/config/devices/others/delete')->assertRedirect('/member/config/devices');

        $this->assertSame('guest', $this->me($other));
        $this->assertSame([true], array_column($this->devices($here), 'current'));
        $this->assertSame('others', $this->securityRecords('session.revoked')[0]['context']['scope']);
    }

    public function test_the_list_leaves_out_what_the_guard_would_refuse(): void
    {
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $guard = $this->guard();
        foreach ([
            'an older generation' => fn (array $d): array => [$guard->generationKey() => -1] + $d,
            'past the absolute lifetime' => fn (array $d): array => [$guard->signedInAtKey() => now()->subMinutes($guard->absoluteMinutes() + 1)->getTimestamp()] + $d,
            'no login' => fn (array $d): array => array_diff_key($d, [$guard->getName() => 1]),
        ] as $why => $change) {
            $other = $this->signIn($member);
            $this->assertCount(2, $this->devices($here), $why);
            $this->rewrite($this->sessionId($other), $change);
            $this->assertCount(1, $this->devices($here), $why);
            $this->assertSame('guest', $this->me($other), $why);
        }

        $idle = $this->signIn($member);
        DB::table('sessions')->where('id', $this->sessionId($idle))->update(['last_activity' => now()->subMinutes(43201)->getTimestamp()]);
        $this->assertCount(1, $this->devices($here));
    }

    public function test_a_sign_in_from_before_logins_were_named_can_be_logged_out(): void
    {
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $old = $this->signIn($member);
        $this->rewrite($this->sessionId($old), fn (array $d): array => array_diff_key($d, [$this->guard()->loginKeyName() => 1, $this->guard()->signedInAtKey() => 1]));

        $device = $this->devices($here)[1];
        $this->assertNull($device['signedInAt']);
        $this->assertSame([true, false], array_column($this->devices($old), 'current'));
        $this->configureVapid();
        $this->subscribe($old, 'old')->assertNoContent();
        $this->send($here, 'POST', "/member/config/devices/{$device['key']}/delete")->assertRedirect();

        $this->assertSame('guest', $this->me($old));
        $this->assertSame([], $this->subscribed($member));
    }

    public function test_a_request_running_as_a_sign_in_from_before_logins_were_named_is_logged_out_registers_no_push(): void
    {
        $this->configureVapid();
        $member = Member::factory()->create();
        $old = $this->signIn($member);
        $this->rewrite($this->sessionId($old), fn (array $d): array => array_diff_key($d, [$this->guard()->loginKeyName() => 1]));
        Route::middleware('web')->get('/_probe/late-push', function () use ($member) {
            SessionRevocation::revokeLogin($member->fresh(), MemberSessions::currentKey(session()->driver()));
            try {
                app(RegisterPushDevice::class)($member, session()->driver(), 'https://push.example.com/late', str_repeat('k', 87), str_repeat('a', 22), 'aes128gcm');
            } catch (AuthenticationException) {
                return 'refused';
            }

            return 'registered';
        });

        $this->assertSame('refused', $this->send($old, 'GET', '/_probe/late-push')->getContent());
        $this->assertSame([], $this->subscribed($member));
    }

    public function test_a_sign_in_from_before_logins_were_named_keeps_its_pushes_when_it_logs_out_the_others(): void
    {
        $this->configureVapid();
        $member = Member::factory()->create();
        $old = $this->signIn($member);
        $this->rewrite($this->sessionId($old), fn (array $d): array => array_diff_key($d, [$this->guard()->loginKeyName() => 1, $this->guard()->generationKey() => 1]));
        $other = $this->signIn($member);
        $this->subscribe($old, 'old')->assertNoContent();
        $this->subscribe($other, 'other')->assertNoContent();

        $this->send($old, 'POST', '/member/config/devices/others/delete')->assertRedirect();

        $this->assertSame(['old'], $this->subscribed($member));
        $this->assertSame((string) $member->getKey(), $this->me($old));
    }

    public function test_one_sign_in_held_in_two_rows_is_one_device(): void
    {
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $moving = $this->signIn($member);
        $row = (array) DB::table('sessions')->where('id', $this->sessionId($moving))->first();
        DB::table('sessions')->insert(['id' => str_repeat('m', 40)] + $row);

        $devices = $this->devices($here);
        $this->assertCount(2, $devices);
        $this->send($here, 'POST', "/member/config/devices/{$devices[1]['key']}/delete")->assertRedirect();

        $this->assertSame([$this->sessionId($here)], DB::table('sessions')->where('user_id', $member->getKey())->pluck('id')->all());
    }

    public function test_the_other_devices_are_listed_by_last_use(): void
    {
        $member = Member::factory()->create();
        foreach ([self::IPHONE => '09:00', self::WINDOWS => '10:00', 'Firefox/1 Linux' => '08:00'] as $agent => $time) {
            $this->travelTo("2026-12-01 {$time}:00");
            $this->signIn($member, $agent);
        }
        $this->travelTo('2026-12-01 11:00:00');
        $here = $this->signIn($member);

        $this->assertSame(['Chrome (Windows)', 'Chrome (Windows)', 'Safari (iPhone)', 'Firefox (Linux)'], array_column($this->devices($here), 'name'));
    }

    public function test_the_page_tells_the_browser_which_sign_in_its_pushes_belong_to(): void
    {
        $this->configureVapid();
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $key = MemberSessions::of($member->fresh())[0]->key;

        $this->send($here, 'GET', '/member/config/devices')->assertInertia(fn (AssertableInertia $page) => $page->where('push.login', $key));
        $this->subscribe($here, 'here')->assertNoContent();
        $this->assertSame($key, $member->pushSubscriptions()->sole()->login_key);
    }

    public function test_encrypted_sessions_are_listed(): void
    {
        config(['session.encrypt' => true]);
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $this->signIn($member);

        $this->assertCount(2, $this->devices($here));

        DB::table('sessions')->where('id', '!=', $this->sessionId($here))->update(['payload' => base64_encode('{}')]);
        $this->assertCount(1, $this->devices($here), 'a row the store cannot read is no sign-in');
    }

    public function test_a_driver_that_cannot_list_still_logs_out_the_others(): void
    {
        config(['session.driver' => 'file', 'session.files' => $files = storage_path('framework/testing/devices-'.getmypid())]);
        @mkdir($files, recursive: true);

        try {
            $member = Member::factory()->create();
            $here = $this->signIn($member);
            $other = $this->signIn($member);

            $this->assertNull($this->devices($here));
            $this->send($here, 'POST', '/member/config/devices/others/delete')->assertRedirect();

            $this->assertSame('guest', $this->me($other));
            $this->assertSame((string) $member->getKey(), $this->me($here));
        } finally {
            $this->app['files']->deleteDirectory($files);
        }
    }

    public function test_classic_lists_and_logs_out(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $this->send($here, 'GET', '/member/config?category=devices')->assertOk()
            ->assertSee('Chrome (Windows)')->assertDontSee('member_config_devices_others', false);

        $other = $this->signIn($member, self::IPHONE);
        $key = array_find(MemberSessions::of($member->fresh()), fn ($session): bool => $session->userAgent === self::IPHONE)->key;
        $this->send($here, 'GET', '/member/config?category=devices')->assertOk()
            ->assertSee('Safari (iPhone)')->assertSee("/member/config/devices/{$key}/delete", false)->assertSee('member_config_devices_others', false);

        $this->send($here, 'POST', "/member/config/devices/{$key}/delete")->assertRedirect('/member/config?category=devices');
        $this->assertSame('guest', $this->me($other));
    }

    /** @param array<string, string> $jar */
    private function subscribe(array &$jar, string $name): TestResponse
    {
        static $key = null;
        $key ??= VAPID::createVapidKeys()['publicKey'];

        return $this->send($jar, 'POST', '/push/subscriptions', [
            'endpoint' => "https://push.example.com/{$name}",
            'keys' => ['p256dh' => $key, 'auth' => 'YWJjZGVmZ2hpamtsbW5vcA'],
        ], ['HTTP_ACCEPT' => 'application/json']);
    }

    private function subscribed(Member $member): array
    {
        return $member->pushSubscriptions()->orderBy('endpoint')->pluck('endpoint')->map(fn (string $url): string => basename($url))->all();
    }

    public function test_a_logged_out_device_gets_no_more_pushes(): void
    {
        $this->configureVapid();
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $lost = $this->signIn($member);
        $third = $this->signIn($member);
        foreach (['here' => &$here, 'lost' => &$lost, 'third' => &$third] as $name => &$jar) {
            $this->subscribe($jar, $name)->assertNoContent();
        }
        unset($jar);
        $member->updatePushSubscription('https://push.example.com/unnamed');
        $stranger = Member::factory()->create();
        $stranger->updatePushSubscription('https://push.example.com/stranger');

        $key = ReauthLogin::digest(json_decode(base64_decode(DB::table('sessions')->where('id', $this->sessionId($lost))->value('payload')), true)[$this->guard()->loginKeyName()]);
        $this->send($here, 'POST', "/member/config/devices/{$key}/delete")->assertRedirect();
        $this->assertSame(['here', 'third', 'unnamed'], $this->subscribed($member));

        $this->send($here, 'POST', '/member/config/devices/others/delete')->assertRedirect();
        $this->assertSame(['here'], $this->subscribed($member));

        DB::transaction(fn () => SessionRevocation::revokeMember(Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail()));
        $this->assertSame([], $this->subscribed($member));
        $this->assertSame(['stranger'], $this->subscribed($stranger));
    }

    public function test_logging_out_a_device_that_never_named_its_pushes_ends_them(): void
    {
        $this->configureVapid();
        $member = Member::factory()->create();
        $here = $this->signIn($member);
        $lost = $this->signIn($member);
        $this->subscribe($here, 'here')->assertNoContent();
        // Registered before subscriptions named their sign-in, and the browser has opened no page since.
        $member->updatePushSubscription('https://push.example.com/lost');
        $stranger = Member::factory()->create();
        $stranger->updatePushSubscription('https://push.example.com/stranger');

        $this->send($here, 'POST', "/member/config/devices/{$this->devices($here)[1]['key']}/delete")->assertRedirect();

        $this->assertSame('guest', $this->me($lost));
        $this->assertSame(['here'], $this->subscribed($member));
        $this->assertSame(['stranger'], $this->subscribed($stranger));
    }

    public function test_the_log_outs_run_one_at_a_time_per_session(): void
    {
        foreach (['destroy', 'destroy_others'] as $name) {
            $this->assertNotNull(Route::getRoutes()->getByName("member.config.devices.{$name}")->locksFor(), "[{$name}] lost its session block");
        }
    }

    /** Runs `$revoke` once, after the request passed the guard and before its action reads the member under the lock. */
    private function onceBehindTheDoor(callable $revoke): void
    {
        Member::retrieved(function () use ($revoke): void {
            static $done = false;
            if (! $done && $this->guard()->hasUser()) {
                $done = true;
                $revoke();
            }
        });
    }

    public function test_a_device_logged_out_while_it_registers_is_refused(): void
    {
        $this->configureVapid();
        $member = Member::factory()->create();
        $lost = $this->signIn($member);
        $this->onceBehindTheDoor(fn () => ReauthLogin::end((int) $member->getKey(), session($this->guard()->loginKeyName()), null));

        $this->subscribe($lost, 'lost')->assertUnauthorized();

        $this->assertSame([], $this->subscribed($member));
    }

    public function test_a_session_revoked_after_the_door_registers_nothing_and_logs_nobody_out(): void
    {
        $member = Member::factory()->create();
        $session = app('session')->driver();
        $session->put($this->guard()->generationKey(), 0);
        $session->put('password_hash_member', $this->guard()->hashPasswordForCookie($member->getAuthPassword()));
        DB::transaction(fn () => SessionRevocation::revokeMember(Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail()));

        foreach ([
            fn () => app(RegisterPushDevice::class)($member->fresh(), $session, 'https://push.example.com/lost', 'k', 'a', 'aes128gcm'),
            fn () => app(LogOutOtherDevices::class)($member->fresh(), $session),
        ] as $act) {
            try {
                $act();
                $this->fail('A revoked session was let through.');
            } catch (AuthenticationException) {
            }
        }

        $this->assertSame([], $this->subscribed($member));
        $this->assertSame(1, (int) $member->fresh()->session_generation);
    }
}
