<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\KnownBrowsers;
use App\Auth\SessionRevocation;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Models\KnownBrowser;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Notifications\Member\NewBrowserLoginNotification;
use App\Notifications\Member\PasswordChangedNotification;
use App\Notifications\Member\SecondStepFailedNotification;
use App\Support\Housekeeping;
use App\Support\SurfaceMode;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PragmaRX\Google2FA\Google2FA;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Mime\Email;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;

/**
 * Pins docs/internals/sessions.md, "Known browsers", and security.md, "Sign-in notices". Each browser is a
 * cookie jar sent through the real session middleware, as in MemberDevicesTest.
 */
class KnownBrowserTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private const COOKIE = 'openpne-browser';

    private const WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36';

    private const SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    private Member $member;

    private string $agent = self::WINDOWS;

    protected function setUp(): void
    {
        parent::setUp();

        config(['session.driver' => 'database', 'openpne.surface_mode' => 'modern_default']);
        Notification::fake();
        $this->withoutMiddleware(ThrottleRequests::class);
        Route::middleware('web')->get('/_probe/me', fn () => (string) (Auth::guard('member')->id() ?? 'guest'));
        // The primary member cannot be banned.
        Member::factory()->create();
        $this->member = Member::factory()->create();
    }

    /** @param array<string, mixed> $jar */
    private function send(array &$jar, string $method, string $uri, array $data = []): TestResponse
    {
        $this->freshRequestState();
        $this->app->forgetInstance('auth.driver');
        Cookie::flushQueuedCookies();
        // Fortify's controllers keep the guard, and so the session, of the first request they served.
        foreach (Route::getRoutes() as $route) {
            $route->flushController();
        }
        $encrypt = fn (string $name, string $value): string => encrypt(CookieValuePrefix::create($name, app('encrypter')->getKey()).$value, false);
        $cookies = [];
        foreach ($jar as $name => $value) {
            $cookies[$name] = is_array($value) ? $value : $encrypt($name, $value);
        }

        $response = $this->call($method, $uri, $data, $cookies, [], ['HTTP_USER_AGENT' => $this->agent]);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === self::COOKIE || str_ends_with($cookie->getName(), 'session')) {
                $jar[$cookie->getName()] = (string) $response->getCookie($cookie->getName())->getValue();
            }
        }

        return $response;
    }

    /** @param array<string, mixed> $jar */
    private function signIn(array &$jar, ?Member $member = null, string $password = 'password'): void
    {
        $member ??= $this->member;
        $this->send($jar, 'POST', '/login', ['email' => $member->email, 'password' => $password])->assertRedirect();
        $this->assertSignedIn($jar, $member);
    }

    /** @param array<string, mixed> $jar */
    private function assertSignedIn(array &$jar, ?Member $member = null): void
    {
        $this->assertSame((string) ($member ?? $this->member)->getKey(), $this->send($jar, 'GET', '/_probe/me')->getContent());
    }

    /** @param array<string, mixed> $jar */
    private function signOut(array &$jar): void
    {
        $this->send($jar, 'POST', '/logout')->assertRedirect();
    }

    private function assertTold(int $times, ?Member $member = null): void
    {
        Notification::assertSentToTimes($member ?? $this->member, NewBrowserLoginNotification::class, $times);
    }

    private function assertToldOfFailure(int $times): void
    {
        Notification::assertSentToTimes($this->member, SecondStepFailedNotification::class, $times);
    }

    private function withTotp(): void
    {
        app(EnableTwoFactorAuthentication::class)($this->member, force: true);
        $this->member->forceFill(['two_factor_confirmed_at' => now()])->save();
    }

    private function otp(): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($this->member->fresh()->two_factor_secret));
    }

    public function test_only_the_first_sign_in_from_a_browser_is_told(): void
    {
        $this->captureSecurityLog();
        $jar = [];
        $this->signIn($jar);
        $this->assertTold(1);
        $this->assertSame((string) $this->member->getKey(), (string) $this->assertOneSecurityEvent('login.new_browser')['member_id']);

        $this->signOut($jar);
        $this->signIn($jar);
        $this->assertTold(1);

        $another = [];
        $this->signIn($another);
        $this->assertTold(2);
        $this->assertSame(2, KnownBrowser::count());
    }

    public function test_the_mail_names_the_time_and_the_device_and_what_to_do(): void
    {
        config(['app.timezone' => 'Asia/Tokyo']);
        $mail = (new NewBrowserLoginNotification(1767225600, 'Chrome (Windows)', 'ja'))->locale('ja');
        $this->app->setLocale('ja');
        $body = $mail->toMail($this->member)->viewData['body'];

        $this->assertStringContainsString('2026年01月01日 09:00 (Asia/Tokyo)', $body);
        $this->assertStringContainsString('Chrome (Windows)', $body);
        $this->assertStringContainsString(route('member.config.password.edit'), $body);
        $this->assertStringContainsString(route('password.request'), $body);
        $this->assertStringContainsString('不明な端末', (new SecondStepFailedNotification(0, null, 'ja'))->toMail($this->member)->viewData['body']);
    }

    public function test_the_cookie_is_random_long_lived_and_kept_only_as_a_digest(): void
    {
        $jar = [];
        $response = $this->send($jar, 'POST', '/login', ['email' => $this->member->email, 'password' => 'password']);

        $cookie = $response->getCookie(self::COOKIE);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $cookie->getValue());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertEqualsWithDelta(now()->addDays(400)->getTimestamp(), $cookie->getExpiresTime(), 5);
        $this->assertSame(hash('sha256', (string) $cookie->getValue()), KnownBrowser::sole()->token_hash);
        $this->assertStringNotContainsString((string) $cookie->getValue(), base64_decode(DB::table('sessions')->sole()->payload));
    }

    public function test_a_shared_browser_is_known_to_each_member_apart(): void
    {
        $other = Member::factory()->create();
        $jar = [];
        $this->signIn($jar);
        $cookie = $jar[self::COOKIE];
        $this->signOut($jar);
        $this->signIn($jar, $other);

        $this->assertSame($cookie, $jar[self::COOKIE]);
        $this->assertTold(1, $other);

        $this->signOut($jar);
        $this->signIn($jar);
        $this->assertTold(1);
    }

    /** InputBag throws on an array where a string is asked for, which would let its sender in untold. */
    public function test_a_cookie_that_is_no_token_reads_as_an_unknown_browser(): void
    {
        foreach ([['x' => 'y'], 'short', str_repeat('a', 64)] as $i => $value) {
            $jar = [self::COOKIE => $value];
            $this->signIn($jar);
            $this->assertTold($i + 1);
        }
    }

    public function test_a_browser_signed_out_from_the_list_is_a_first_one_again(): void
    {
        $owner = $intruder = [];
        $this->signIn($owner);
        $this->signIn($intruder);
        $this->assertTold(2);

        $key = $this->otherDevice($owner);
        $this->send($owner, 'POST', "/member/config/devices/{$key}/delete")->assertRedirect();

        $this->signIn($intruder);
        $this->assertTold(3);
        $this->signOut($owner);
        $this->signIn($owner);
        $this->assertTold(3);
    }

    /** @param array<string, mixed> $jar */
    private function otherDevice(array &$jar): string
    {
        $page = $this->send($jar, 'GET', '/member/config/devices')->assertOk()->viewData('page');

        return collect($page['props']['devices'])->firstWhere('current', false)['key'];
    }

    /** Its cookie names the later sign-in, which it signed out of; the earlier one is what the owner sees and ends. */
    public function test_ending_an_earlier_sign_in_of_a_browser_forgets_it_too(): void
    {
        $owner = $intruder = [];
        $this->signIn($owner);
        $this->signIn($intruder);
        $again = [self::COOKIE => $intruder[self::COOKIE]];
        $this->signIn($again);
        $this->signOut($again);
        $this->assertTold(2);

        $this->send($owner, 'POST', "/member/config/devices/{$this->otherDevice($owner)}/delete")->assertRedirect();

        $this->assertSame(1, KnownBrowser::count());
        $this->signIn($again);
        $this->assertTold(3);
    }

    public function test_ending_an_earlier_sign_in_of_the_browser_in_use_keeps_it_known(): void
    {
        $jar = [];
        $this->signIn($jar);
        $again = [self::COOKIE => $jar[self::COOKIE]];
        $this->signIn($again);

        $this->send($again, 'POST', "/member/config/devices/{$this->otherDevice($again)}/delete")->assertRedirect();

        $this->signOut($again);
        $this->signIn($again);
        $this->assertTold(1);
    }

    /** The second press carries the cookies the first one did, as neither has been answered. */
    public function test_a_sign_in_form_sent_twice_is_told_once(): void
    {
        $jar = [];
        $this->send($jar, 'GET', '/login');
        $second = $jar;
        $row = DB::table('sessions')->first();
        $this->signIn($jar);
        DB::table('sessions')->insertOrIgnore((array) $row);
        $this->signIn($second);

        $this->assertSame($jar[self::COOKIE], $second[self::COOKIE]);
        $this->assertTold(1);
        $this->assertSame(1, KnownBrowser::count());
    }

    public function test_the_mail_is_in_the_members_language_or_the_sites_never_the_browsers(): void
    {
        config(['openpne.site_locale' => 'ja']);
        $jar = [];
        $this->send($jar, 'GET', '/login');
        $this->send($jar, 'POST', '/locale', ['locale' => 'en']);
        $this->signIn($jar);

        Notification::assertSentTo($this->member, NewBrowserLoginNotification::class, fn ($mail): bool => $mail->locale === 'ja');
    }

    public function test_the_links_of_both_mails_open_on_every_surface_mode(): void
    {
        foreach (SurfaceMode::cases() as $mode) {
            config(['openpne.surface_mode' => $mode->value]);
            foreach ([new NewBrowserLoginNotification(0, null, 'en'), new SecondStepFailedNotification(0, null, 'en')] as $mail) {
                preg_match_all('#^https?://\S+$#m', $mail->toMail($this->member)->viewData['body'], $links);
                $this->assertNotEmpty($links[0]);
                foreach ($links[0] as $link) {
                    $this->freshRequestState();
                    $status = $this->actingAs($this->member)->get($link)->status();
                    $this->assertContains($status, [200, 302], "{$mode->value}: {$link}");
                }
            }
        }
    }

    public function test_a_withdrawal_that_starts_forgets_every_browser(): void
    {
        $jar = [];
        $this->signIn($jar);

        DB::transaction(fn () => SessionRevocation::revokeWithdrawing(Member::whereKey($this->member->getKey())->lockForUpdate()->sole()));

        $this->assertSame(0, KnownBrowser::count());
    }

    /** Signed out, the intruder's browser is in no list; the password change still reaches it. */
    public function test_ending_the_others_forgets_browsers_already_signed_out_and_keeps_the_one_in_use(): void
    {
        $owner = $intruder = [];
        $this->signIn($intruder);
        $this->signOut($intruder);
        $this->signIn($owner);
        $this->assertSame(2, KnownBrowser::count());

        $this->send($owner, 'POST', '/member/config/devices/others/delete')->assertRedirect();

        $this->assertSame(hash('sha256', $owner[self::COOKIE]), KnownBrowser::sole()->token_hash);
        $this->signIn($intruder);
        $this->assertTold(3);
    }

    public function test_a_password_reset_and_a_ban_forget_every_browser(): void
    {
        $jar = [];
        $this->signIn($jar);
        $this->signOut($jar);
        $this->send($jar, 'POST', '/reset-password', [
            'token' => Password::broker('members')->createToken($this->member), 'email' => $this->member->email,
            'password' => 'a-brand-new-Passw0rd', 'password_confirmation' => 'a-brand-new-Passw0rd',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, KnownBrowser::count());

        $another = [];
        $this->signIn($another, password: 'a-brand-new-Passw0rd');
        $this->assertTold(2);

        app(RejectMemberLogin::class)($this->member->fresh(), Member::factory()->administrator()->create());
        $this->assertSame(0, KnownBrowser::count());
    }

    public function test_the_sign_in_that_completes_a_registration_is_not_told_and_makes_the_browser_known(): void
    {
        $token = Str::random(40);
        RegistrationToken::create(['email' => 'new@example.com', 'token' => hash('sha256', $token), 'created_at' => now()]);
        $jar = [];
        $this->send($jar, 'POST', "/register/{$token}", [
            'name' => 'New', 'password' => 'a-brand-new-Passw0rd', 'password_confirmation' => 'a-brand-new-Passw0rd',
        ]);
        $member = Member::where('email', 'new@example.com')->sole();
        $this->assertSignedIn($jar, $member);
        $this->assertTold(0, $member);

        $this->signOut($jar);
        $this->signIn($jar, $member, 'a-brand-new-Passw0rd');
        $this->assertTold(0, $member);
    }

    private function seen(int $daysAgo): void
    {
        $this->member->forceFill(['last_login_at' => now()->subDays($daysAgo)])->save();
    }

    public function test_the_first_browser_of_a_member_seen_lately_is_told_on_the_site_and_in_the_next_mail(): void
    {
        $this->captureSecurityLog();
        $this->seen(89);
        $first = $second = $third = [];
        $this->agent = self::SAFARI;
        $this->signIn($first);

        $this->assertTold(0);
        $this->assertOneSecurityEvent('login.new_browser');
        $row = $this->member->notifications()->sole();
        $this->assertSame(['kind' => 'first_browser_recorded', 'device' => 'Safari (iPhone)'], $row->data);
        $at = now()->getTimestamp();

        $this->signOut($first);
        $this->signIn($first);
        $this->assertTold(0);

        $this->agent = self::WINDOWS;
        $this->travel(3)->days();
        $this->signIn($second);
        $this->assertTold(1);
        Notification::assertSentTo($this->member, NewBrowserLoginNotification::class, fn ($mail): bool => abs($mail->first['at'] - $at) < 5 && $mail->first['device'] === 'Safari (iPhone)' && $mail->device === 'Chrome (Windows)');

        $this->signIn($third);
        $this->assertTold(2);
        $this->assertCount(1, Notification::sent($this->member, NewBrowserLoginNotification::class, fn ($mail): bool => $mail->first !== null));
        $this->assertSame(1, $this->member->notifications()->count());
    }

    /** Whoever lets themselves into an account nobody uses would otherwise go untold until its owner came back. */
    public function test_a_member_not_seen_lately_is_mailed_of_the_first_browser_too(): void
    {
        $this->seen(90);
        $jar = [];
        $this->signIn($jar);

        $this->assertTold(1);
        $this->assertSame(0, $this->member->notifications()->count());
    }

    /** No row left is not the same as none ever recorded. */
    public function test_a_first_browser_since_forgotten_leaves_no_second_first_one(): void
    {
        $this->seen(1);
        $jar = [];
        $this->signIn($jar);
        DB::transaction(fn () => SessionRevocation::revokeMember(Member::whereKey($this->member->getKey())->lockForUpdate()->sole()));
        $this->assertSame(0, KnownBrowser::count());

        $this->signIn($jar);

        $this->assertTold(1);
        Notification::assertSentTo($this->member, NewBrowserLoginNotification::class, fn ($mail): bool => $mail->first === null);
    }

    public function test_a_browser_adopted_from_an_older_session_is_the_first_one(): void
    {
        $jar = $another = [];
        $this->signIn($jar);
        $this->forgetTheRecord();
        $this->member->forceFill(['browser_recorded_at' => null])->save();
        $this->assertSignedIn($jar);
        $this->assertSignedIn($jar);
        $this->assertSame(1, KnownBrowser::count());

        $this->signIn($another);

        $this->assertTold(2);
    }

    public function test_a_first_browser_whose_notice_cannot_be_stored_is_mailed(): void
    {
        Exceptions::fake();
        $this->seen(1);
        Schema::drop('notifications');
        $jar = [];
        $this->signIn($jar);

        $this->assertTold(1);
        $this->assertSame(0, KnownBrowser::count());
    }

    public function test_the_first_sign_in_stays_owed_until_a_mail_is_handed_over(): void
    {
        Exceptions::fake();
        $this->seen(1);
        $first = $second = [];
        $this->signIn($first);
        $real = $this->app->make(Dispatcher::class);
        $this->app->instance(Dispatcher::class, $this->brokenDispatcher());
        $this->signIn($second);
        $this->app->instance(Dispatcher::class, $real);
        $this->signOut($second);

        $this->signIn($second);

        Notification::assertSentTo($this->member, NewBrowserLoginNotification::class, fn ($mail): bool => $mail->first !== null);
    }

    public function test_the_mail_names_the_first_sign_in_only_when_it_is_owed(): void
    {
        foreach (['ja', 'en'] as $locale) {
            $this->app->setLocale($locale);
            $body = fn (?array $first): string => (new NewBrowserLoginNotification(1767225600, 'Chrome (Windows)', $locale, first: $first))->toMail($this->member)->viewData['body'];
            $this->assertStringContainsString('Safari (iPhone)', $body(['id' => 1, 'at' => 1766620800, 'device' => 'Safari (iPhone)']));
            $this->assertStringNotContainsString('Safari (iPhone)', $body(null));
        }
    }

    public function test_the_notice_opens_the_device_list_which_marks_it_read(): void
    {
        $this->seen(1);
        $jar = [];
        $this->signIn($jar);
        $row = $this->member->notifications()->sole();
        $sentence = 'Your account was logged in to from Chrome (Windows). If that was not you, change your password.';

        foreach (['modern_default' => '/member/config/devices', 'classic_only' => '/member/config?category=devices'] as $mode => $list) {
            config(['openpne.surface_mode' => $mode]);
            $row->markAsUnread();
            $this->freshRequestState();
            $this->actingAs($this->member)->get('/notifications')->assertOk()->assertSee($sentence);
            $this->assertNull($row->refresh()->read_at);
            $this->get($list)->assertOk();
            $this->assertNotNull($row->refresh()->read_at);
            $this->post("/notifications/{$row->getKey()}/open")->assertRedirect($list);
        }
    }

    /** @param array<string, mixed> $jar */
    private function resetPassword(array &$jar): void
    {
        $this->send($jar, 'POST', '/reset-password', [
            'token' => Password::broker('members')->createToken($this->member), 'email' => $this->member->email,
            'password' => 'a-brand-new-Passw0rd', 'password_confirmation' => 'a-brand-new-Passw0rd',
        ])->assertSessionHasNoErrors();
    }

    public function test_the_sign_in_that_follows_a_reset_in_the_same_browser_is_not_told(): void
    {
        $jar = $another = [];
        $this->signIn($jar);
        $this->signOut($jar);
        $this->resetPassword($jar);
        Notification::assertSentToTimes($this->member, PasswordChangedNotification::class, 1);
        $this->assertSame(0, KnownBrowser::count());

        $this->signIn($jar, password: 'a-brand-new-Passw0rd');
        $this->assertTold(1);
        $this->signOut($jar);
        $this->signIn($jar, password: 'a-brand-new-Passw0rd');
        $this->assertTold(1);

        $this->signIn($another, password: 'a-brand-new-Passw0rd');
        $this->assertTold(2);
    }

    public function test_a_reset_leaves_a_failed_second_step_told(): void
    {
        $this->withTotp();
        $jar = [];
        $this->resetPassword($jar);

        $this->send($jar, 'POST', '/login', ['email' => $this->member->email, 'password' => 'a-brand-new-Passw0rd'])->assertRedirect('/two-factor-challenge');
        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);

        $this->assertToldOfFailure(1);
    }

    public function test_a_reset_vouches_for_no_other_member_and_not_past_the_next_revocation(): void
    {
        $other = Member::factory()->create();
        $jar = [];
        $this->resetPassword($jar);
        $this->signIn($jar, $other);
        $this->assertTold(1, $other);

        $again = [];
        $this->resetPassword($again);
        DB::transaction(fn () => SessionRevocation::revokeMember(Member::whereKey($this->member->getKey())->lockForUpdate()->sole()));
        $this->signIn($again, password: 'a-brand-new-Passw0rd');
        $this->assertTold(1);
    }

    public function test_a_reset_whose_mail_cannot_be_handed_over_vouches_for_nothing(): void
    {
        Exceptions::fake();
        $real = $this->app->make(Dispatcher::class);
        $this->app->instance(Dispatcher::class, $this->brokenDispatcher());
        $jar = [];
        $this->resetPassword($jar);
        $this->app->instance(Dispatcher::class, $real);

        $this->signIn($jar, password: 'a-brand-new-Passw0rd');

        $this->assertTold(1);
    }

    /** As every session is when the record is added to a running site. */
    public function test_a_session_older_than_the_record_makes_its_browser_known_untold(): void
    {
        $jar = [];
        $this->signIn($jar);
        $this->assertTold(1);
        $this->forgetTheRecord();
        unset($jar[self::COOKIE]);

        // Two requests of one page load, neither carrying the cookie the other was given.
        $second = $jar;
        $row = DB::table('sessions')->first();
        $this->assertSignedIn($jar);
        DB::table('sessions')->where('id', $row->id)->update(['payload' => $row->payload]);
        $this->assertSignedIn($second);
        $this->assertSame($jar[self::COOKIE], $second[self::COOKIE]);
        // No row before the stored session names it, or ending the sign-in meanwhile would leave one behind.
        $this->assertSame(0, KnownBrowser::count());
        $this->assertSignedIn($jar);
        $this->assertSame(1, KnownBrowser::count());

        $this->signOut($jar);
        $this->signIn($jar);
        $this->assertTold(1);
    }

    /** A public file's response goes out without its cookies, so the browser holds none after it. */
    public function test_a_session_older_than_the_record_is_given_the_cookie_until_it_comes_back(): void
    {
        $jar = [];
        $this->signIn($jar);
        $this->forgetTheRecord();
        unset($jar[self::COOKIE]);

        $this->send($jar, 'GET', '/site-icon/192.png');
        $this->assertArrayNotHasKey(self::COOKIE, $jar);
        $this->assertSignedIn($jar);
        $this->assertArrayHasKey(self::COOKIE, $jar);
        $this->assertSignedIn($jar);

        $this->signOut($jar);
        $this->signIn($jar);
        $this->assertTold(1);
    }

    public function test_a_session_older_than_the_record_makes_one_browser_known_whatever_cookies_it_shows(): void
    {
        $jar = [];
        $this->signIn($jar);
        $this->forgetTheRecord();
        unset($jar[self::COOKIE]);

        $this->assertSignedIn($jar);
        $jar[self::COOKIE] = str_repeat('a', 64);
        $this->assertSignedIn($jar);
        $this->assertSignedIn($jar);

        $this->assertSame(hash('sha256', str_repeat('a', 64)), KnownBrowser::sole()->token_hash);
    }

    private function forgetTheRecord(): void
    {
        KnownBrowser::query()->delete();
        foreach (DB::table('sessions')->get() as $row) {
            $data = json_decode(base64_decode($row->payload), true);
            unset($data['known_browser']);
            DB::table('sessions')->where('id', $row->id)->update(['payload' => base64_encode(json_encode($data))]);
        }
    }

    /** Only the browser that signed in is known: a session moved elsewhere makes no other one so. */
    public function test_a_session_without_its_cookie_is_given_no_new_one(): void
    {
        $jar = [];
        $this->signIn($jar);
        unset($jar[self::COOKIE]);
        $this->travel(1)->days();

        $this->assertSignedIn($jar);

        $this->assertArrayNotHasKey(self::COOKIE, $jar);
    }

    public function test_daily_use_keeps_the_browser_known_past_the_absolute_lifetime_of_its_session(): void
    {
        $jar = [];
        $this->signIn($jar);
        foreach ([...array_fill(0, 15, 25), 24] as $days) {
            $this->travel($days)->days();
            $this->assertSignedIn($jar);
        }
        $this->travel(2)->days();
        $this->assertSame('guest', $this->send($jar, 'GET', '/_probe/me')->getContent());
        app(Housekeeping::class)->run();

        $this->signIn($jar);
        $this->assertTold(1);
    }

    public function test_a_browser_unused_for_400_days_is_a_first_one_again_and_its_row_is_pruned(): void
    {
        $jar = [];
        $this->signIn($jar);
        $this->signOut($jar);
        $this->travel(400)->days();

        $this->signIn($jar);
        $this->assertTold(2);
        $this->assertSame(1, KnownBrowser::count());

        $this->travel(400)->days();
        app(Housekeeping::class)->run();
        $this->assertSame(0, KnownBrowser::count());
    }

    public function test_a_wrong_code_from_an_unknown_browser_is_told_once_a_day_and_makes_nothing_known(): void
    {
        $this->withTotp();
        $jar = [];
        $this->send($jar, 'POST', '/login', ['email' => $this->member->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->assertToldOfFailure(0);

        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);
        $this->send($jar, 'POST', '/two-factor-challenge', ['recovery_code' => 'wrong']);
        $this->assertToldOfFailure(1);
        $this->assertSame(0, KnownBrowser::count());

        $this->travel(86401)->seconds();
        $this->send($jar, 'POST', '/login', ['email' => $this->member->email, 'password' => 'password']);
        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);
        $this->assertToldOfFailure(2);

        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => $this->otp()])->assertSessionHasNoErrors()->assertRedirect('/');
        $this->assertSignedIn($jar);
        $this->assertTold(1);
    }

    public function test_a_wrong_code_is_told_when_the_record_cannot_be_read(): void
    {
        Exceptions::fake();
        $this->withTotp();
        $jar = [self::COOKIE => str_repeat('a', 64)];
        $this->send($jar, 'POST', '/login', ['email' => $this->member->email, 'password' => 'password']);
        Schema::drop('known_browsers');

        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);

        $this->assertToldOfFailure(1);
    }

    public function test_a_wrong_code_from_a_known_browser_is_not_told(): void
    {
        $jar = [];
        $this->signIn($jar);
        $this->signOut($jar);
        $this->withTotp();

        $this->send($jar, 'POST', '/login', ['email' => $this->member->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);

        $this->assertToldOfFailure(0);
    }

    public function test_a_failed_passkey_challenge_is_told(): void
    {
        $this->holdPasskey(FakeAuthenticator::forApp());
        foreach (['passkey', 'recovery code'] as $i => $with) {
            $jar = [];
            $this->travel(2 * $i)->days();
            $this->send($jar, 'POST', '/login', ['email' => $this->member->email, 'password' => 'password'])->assertRedirect('/login/passkey');
            if ($with === 'passkey') {
                $options = $this->send($jar, 'GET', '/login/passkey/options')->json('options');
                $this->send($jar, 'POST', '/login/passkey', ['credential' => FakeAuthenticator::forApp()->assert($options)]);
            } else {
                $this->send($jar, 'POST', '/login/passkey/recovery', ['recovery_code' => 'wrong']);
            }
            $this->assertToldOfFailure($i + 1);
        }
    }

    private function holdPasskey(FakeAuthenticator $authenticator): void
    {
        $options = app(GenerateRegistrationOptions::class)($this->member);
        $credential = WebAuthn::fromJson(json_encode($authenticator->attest(WebAuthn::toBrowserArray($options))), PublicKeyCredential::class);
        app(StorePasskey::class)($this->member, 'phone', $credential, $options);
        $this->member->forceFill(['two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['a-code']))])->save();
    }

    private function brokenDispatcher(): Dispatcher
    {
        return new class implements Dispatcher
        {
            public function send($notifiables, $notification): void
            {
                throw new RuntimeException('The queue is down.');
            }

            public function sendNow($notifiables, $notification, ?array $channels = null): void
            {
                $this->send($notifiables, $notification);
            }
        };
    }

    public function test_a_mail_that_cannot_be_handed_over_leaves_the_sign_in_and_is_owed_at_the_next(): void
    {
        Exceptions::fake();
        $real = $this->app->make(Dispatcher::class);
        $this->app->instance(Dispatcher::class, $this->brokenDispatcher());

        $jar = [];
        $this->signIn($jar);
        Exceptions::assertReported(RuntimeException::class);

        $this->app->instance(Dispatcher::class, $real);
        $this->signOut($jar);
        $this->signIn($jar);
        $this->assertTold(1);
    }

    /** The real channel over one mailer, on the given queue. */
    private function realMail(string $mailer, string $queue): void
    {
        $channels = new ChannelManager($this->app);
        Notification::swap($channels);
        $this->app->instance(Dispatcher::class, $channels);
        config(['queue.default' => $queue, 'mail.default' => $mailer, 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        Mail::purge();
    }

    /** @return list<Email> */
    private function mails(): array
    {
        return $this->app->make('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->map(fn ($sent) => $sent->getOriginalMessage())->values()->all();
    }

    /** On a site without a worker the mail goes out after the response, where no one is left to catch its failure. */
    public function test_a_mail_that_fails_after_the_response_is_owed_at_the_next_sign_in(): void
    {
        Exceptions::fake();
        $this->seen(1);
        $first = $jar = [];
        $this->agent = self::SAFARI;
        $this->signIn($first);
        $this->agent = self::WINDOWS;

        $this->realMail('smtp', 'deferred');
        $this->signIn($jar);
        $this->signOut($jar);
        $this->assertSame(1, KnownBrowser::count());
        $this->assertNotNull(KnownBrowser::sole()->unmailed_at);

        $this->realMail('array', 'deferred');
        $this->signIn($jar);
        $this->assertCount(1, $this->mails());
        $this->assertStringContainsString('Safari (iPhone)', (string) $this->mails()[0]->getTextBody());
        $this->assertNull(KnownBrowser::whereNotNull('unmailed_at')->first());
        $this->signOut($jar);
        $this->signIn($jar);
        $this->assertCount(1, $this->mails());
    }

    public function test_a_second_step_mail_that_fails_after_the_response_is_tried_again_after_a_minute(): void
    {
        Exceptions::fake();
        $this->withTotp();
        $jar = [];
        $this->realMail('smtp', 'deferred');
        $this->send($jar, 'POST', '/login', ['email' => $this->member->email, 'password' => 'password']);
        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);

        $this->realMail('array', 'deferred');
        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);
        $this->assertCount(0, $this->mails());
        $this->travel(61)->seconds();
        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);

        $this->assertCount(1, $this->mails());
    }

    public function test_a_queued_notice_goes_to_the_address_held_when_it_was_made(): void
    {
        $this->withTotp();
        $this->realMail('array', 'database');
        $held = $this->member->email;
        $jar = $another = [];
        $this->send($jar, 'POST', '/login', ['email' => $held, 'password' => 'password']);
        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => '000000']);
        $this->send($jar, 'POST', '/two-factor-challenge', ['code' => $this->otp()]);
        $this->assertSignedIn($jar);
        $this->resetPassword($another);
        $this->member->forceFill(['email' => 'later@example.com'])->save();

        Artisan::call('queue:work', ['--stop-when-empty' => true, '--memory' => 4096]);

        $this->assertSame([$held, $held, $held], array_map(fn (Email $mail): string => $mail->getTo()[0]->getAddress(), $this->mails()));
    }

    /** What an update finds in the queue. */
    public function test_a_notice_queued_before_its_later_fields_existed_is_still_sent(): void
    {
        foreach ([[new NewBrowserLoginNotification(0, null, 'en'), ['browser', 'first']], [new SecondStepFailedNotification(0, null, 'en'), ['member']], [new PasswordChangedNotification('en'), ['at', 'device']]] as [$mail, $added]) {
            $old = (new ReflectionClass($mail))->newInstanceWithoutConstructor();
            foreach ((new ReflectionClass($mail))->getProperties() as $property) {
                if ($property->isInitialized($mail) && ! in_array($property->getName(), $added, true)) {
                    $property->setValue($old, $property->getValue($mail));
                }
            }

            $this->assertNotEmpty($old->toMail($this->member)->viewData['body']);
            $this->assertSame($this->member->email, $this->member->routeNotificationFor('mail', $old));
            if (method_exists($old, 'failed')) {
                $old->failed();
            }
        }
    }

    public function test_sign_ins_past_the_daily_limit_are_not_mailed_and_stay_owed(): void
    {
        $this->captureSecurityLog();
        for ($i = 0; $i < 11; $i++) {
            $jar = [];
            $this->signIn($jar);
        }
        $this->assertTold(10);
        $this->assertSame(10, KnownBrowser::count());
        $this->assertCount(11, $this->securityRecords('login.new_browser'));

        $this->signOut($jar);
        $this->travel(86401)->seconds();
        $this->signIn($jar);
        $this->assertTold(11);
    }

    public function test_a_record_that_cannot_be_read_leaves_the_sign_in_and_tells(): void
    {
        Exceptions::fake();
        Schema::drop('known_browsers');

        $jar = [];
        $this->signIn($jar);

        $this->assertTold(1);
    }

    /** The request that signed in is still running when another device ends every sign-in. */
    public function test_a_sign_in_revoked_as_it_is_recorded_leaves_no_browser_known(): void
    {
        $this->startSession();
        Auth::guard('member')->login($this->member->fresh());
        $session = $this->app['session.store'];
        KnownBrowser::query()->delete();
        DB::transaction(fn () => SessionRevocation::revokeMember(Member::whereKey($this->member->getKey())->lockForUpdate()->sole()));

        $this->assertNotNull(KnownBrowsers::recordLogin(request(), $session, $this->member));

        $this->assertSame(0, KnownBrowser::count());
    }
}
