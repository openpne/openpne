<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\Reauth\ReauthCodeBudget;
use App\Features\Member\Actions\ForceDisableMemberMfa;
use App\Models\Member;
use App\Notifications\Member\MfaLoginCodesPausedNotification;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;
use Webauthn\PublicKeyCredential;

/** See docs/internals/security.md, "The sign-in code budget". */
class LoginCodeBudgetTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private const PAUSED = 'Authenticator app codes are paused for signing in to your account after too many wrong ones. Use a recovery code or a passkey, or try again tomorrow.';

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->captureSecurityLog();
        $this->member = $this->withTotp(Member::factory()->create());
    }

    private function withTotp(Member $member): Member
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function key(): string
    {
        return 'login-code-failures|'.$this->member->getKey().'|'.hash('sha256', (string) $this->member->two_factor_secret);
    }

    private function failures(): int
    {
        return (int) Cache::get($this->key(), 0);
    }

    private function countFailures(int $times): void
    {
        Cache::put($this->key(), $times, ReauthCodeBudget::PAUSE_SECONDS);
    }

    private function otp(): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($this->member->two_factor_secret));
    }

    private function startChallenge(): void
    {
        $this->post('/login', ['email' => $this->member->email, 'password' => 'password'])->assertRedirect('/two-factor-challenge');
    }

    public function test_codes_are_paused_after_the_consecutive_limit_and_the_member_is_told_once(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->startChallenge();

        for ($i = 0; $i < ReauthCodeBudget::MAX_CONSECUTIVE; $i++) {
            $this->post('/two-factor-challenge', ['code' => '000000'])
                ->assertSessionHasErrors(['code' => __('The provided two factor authentication code was invalid.')]);
        }
        Notification::assertNotSentTo($this->member, MfaLoginCodesPausedNotification::class);

        for ($i = 0; $i < 2; $i++) {
            $this->post('/two-factor-challenge', ['code' => $this->otp()])
                ->assertRedirect('/two-factor-challenge')
                ->assertSessionHasErrors(['code' => __(self::PAUSED)]);
        }
        $this->assertGuest();

        Notification::assertSentToTimes($this->member, MfaLoginCodesPausedNotification::class, 1);
        $this->assertSame((string) $this->member->getKey(), (string) $this->assertOneSecurityEvent('mfa.login_codes_paused')['member_id']);

        $this->travel(ReauthCodeBudget::PAUSE_SECONDS + 1)->seconds();
        $this->startChallenge();
        $this->post('/two-factor-challenge', ['code' => $this->otp()])->assertRedirect('/');
        $this->assertAuthenticatedAs($this->member);
    }

    public function test_a_wrong_code_is_counted_on_the_database_cache_store_and_a_right_one_clears_it(): void
    {
        config(['cache.default' => 'database']);
        $this->startChallenge();

        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->assertSame(2, $this->failures());

        $this->post('/two-factor-challenge', ['code' => $this->otp()]);
        $this->assertAuthenticatedAs($this->member);
        $this->assertSame(0, $this->failures());
    }

    /** The database store shares the default connection: counted inside a transaction, the refusal would roll its own count back and be announced again. */
    public function test_the_pause_is_announced_once_on_the_database_cache_store(): void
    {
        config(['cache.default' => 'database']);
        $this->countFailures(ReauthCodeBudget::MAX_CONSECUTIVE);
        $this->startChallenge();

        $this->post('/two-factor-challenge', ['code' => '000000']);
        $this->post('/two-factor-challenge', ['code' => '000000']);

        $this->assertSame(ReauthCodeBudget::MAX_CONSECUTIVE + 2, $this->failures());
        Notification::assertSentToTimes($this->member, MfaLoginCodesPausedNotification::class, 1);
    }

    public function test_a_mail_that_fails_as_the_pause_begins_keeps_the_refusal_and_is_sent_at_a_later_code(): void
    {
        $this->countFailures(ReauthCodeBudget::MAX_CONSECUTIVE);
        $this->startChallenge();
        Exceptions::fake();
        $sent = 0;
        Notification::swap(new class($sent) implements Dispatcher
        {
            private int $calls = 0;

            public function __construct(private int &$sent) {}

            public function send($notifiables, $notification)
            {
                throw_if(++$this->calls <= 2, new RuntimeException('the mail server is down'));
                $this->sent++;
            }

            public function sendNow($notifiables, $notification, ?array $channels = null)
            {
                $this->send($notifiables, $notification);
            }
        });

        // The first fails; the second code retries it and fails too, so the third waits its minute.
        foreach ([[0, 0], [0, 0], [0, 0], [61, 1], [61, 1]] as [$secondsLater, $sentSoFar]) {
            $this->travel($secondsLater)->seconds();
            $this->post('/two-factor-challenge', ['code' => '000000'])
                ->assertRedirect('/two-factor-challenge')
                ->assertSessionHasErrors(['code' => __(self::PAUSED)]);
            $this->assertSame($sentSoFar, $sent);
        }

        Exceptions::assertReportedCount(2);
        $this->assertOneSecurityEvent('mfa.login_codes_paused');
    }

    public function test_a_code_sent_beside_a_wrong_recovery_code_is_counted(): void
    {
        $this->startChallenge();

        $this->post('/two-factor-challenge', ['recovery_code' => 'nope', 'code' => '000000']);

        $this->assertSame(1, $this->failures());
    }

    public function test_a_recovery_code_signs_in_while_codes_are_paused(): void
    {
        $this->countFailures(ReauthCodeBudget::MAX_CONSECUTIVE);
        $this->startChallenge();
        $this->post('/two-factor-challenge', ['code' => $this->otp()])->assertSessionHasErrors('code');

        $this->post('/two-factor-challenge', ['recovery_code' => $this->member->recoveryCodes()[0]]);

        $this->assertAuthenticatedAs($this->member);
    }

    public function test_a_passkey_signs_in_while_codes_are_paused(): void
    {
        $authenticator = FakeAuthenticator::forApp();
        $registration = app(GenerateRegistrationOptions::class)($this->member);
        $credential = WebAuthn::fromJson(json_encode($authenticator->attest(WebAuthn::toBrowserArray($registration))), PublicKeyCredential::class);
        app(StorePasskey::class)($this->member, 'phone', $credential, $registration);

        $this->countFailures(ReauthCodeBudget::MAX_CONSECUTIVE);
        $this->startChallenge();
        $this->post('/two-factor-challenge', ['code' => $this->otp()])->assertSessionHasErrors(['code' => __(self::PAUSED)]);

        $options = $this->getJson('/passkeys/login/options')->assertOk()->json('options');
        $this->postJson('/passkeys/login', ['credential' => $authenticator->assert($options)])->assertOk();

        $this->assertAuthenticatedAs($this->member);
    }

    public function test_attempts_in_another_session_do_not_keep_a_recovery_code_out(): void
    {
        $this->startChallenge();
        foreach (range(1, 6) as $i) {
            $response = $this->post('/two-factor-challenge', ['code' => '000000']);
        }
        $response->assertStatus(429);
        foreach (range(1, 5) as $i) {
            $this->post('/two-factor-challenge', ['recovery_code' => 'nope'])->assertRedirect('/two-factor-challenge');
        }

        $this->flushSession();
        $this->startChallenge();
        $this->post('/two-factor-challenge', ['recovery_code' => $this->member->recoveryCodes()[0]]);

        $this->assertAuthenticatedAs($this->member);
    }

    public function test_recovery_codes_are_throttled_within_a_session(): void
    {
        $this->withCookie((string) config('session.cookie'), str_repeat('a', 40));
        $this->startChallenge();
        $this->withCookie((string) config('session.cookie'), session()->getId());

        foreach (range(1, 5) as $i) {
            $this->post('/two-factor-challenge', ['recovery_code' => 'nope'])->assertRedirect('/two-factor-challenge');
        }

        $this->post('/two-factor-challenge', ['recovery_code' => 'nope'])->assertStatus(429);
    }

    public function test_a_pause_at_sign_in_leaves_a_signed_in_member_the_step_up_whose_right_code_lifts_it(): void
    {
        $this->countFailures(ReauthCodeBudget::MAX_CONSECUTIVE + 1);
        $this->logInMember($this->member);

        $this->post('/member/reauth/email-change', ['current_password' => 'password', 'code' => $this->otp()])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->failures());
    }

    public function test_setting_the_app_up_again_starts_a_new_count(): void
    {
        $this->countFailures(ReauthCodeBudget::MAX_CONSECUTIVE + 1);
        app(ForceDisableMemberMfa::class)($this->member);
        $this->member = $this->withTotp($this->member->fresh());

        $this->startChallenge();
        $this->post('/two-factor-challenge', ['code' => $this->otp()]);

        $this->assertAuthenticatedAs($this->member);
    }

    public function test_a_factor_removed_while_the_code_was_on_its_way_completes_no_sign_in(): void
    {
        $this->startChallenge();
        $otp = $this->otp();
        $fired = false;
        Event::listen(TransactionBeginning::class, function () use (&$fired): void {
            if (! $fired) {
                $fired = true;
                Member::whereKey($this->member->getKey())->update(['two_factor_secret' => null, 'two_factor_confirmed_at' => null]);
            }
        });

        $this->post('/two-factor-challenge', ['code' => $otp])->assertSessionHasErrors('code');

        $this->assertTrue($fired);
        $this->assertGuest();
    }
}
