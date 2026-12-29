<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\ResetMemberPassword;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\WithdrawMember;
use App\Http\Middleware\NoStore;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Notifications\Auth\ResetPasswordNotification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_screen_renders_the_classic_surface_by_default(): void
    {
        $this->get('/forgot-password')
            ->assertStatus(200)
            ->assertSee('id="page_opAuthMailAddress_passwordRecovery"', false)
            ->assertSee('insecure_page', false)
            ->assertSee('name="email"', false);
    }

    public function test_forgot_password_screen_renders_the_modern_surface_when_selected(): void
    {
        config()->set('openpne.surface_mode', 'modern_default');

        $this->get('/forgot-password')
            ->assertStatus(200)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/forgot-password'));
    }

    public function test_reset_password_screen_renders_the_classic_surface_with_token_and_email(): void
    {
        $this->get('/reset-password/the-token?email=member@example.com')
            ->assertStatus(200)
            ->assertSee('id="page_opAuthMailAddress_passwordRecoveryComplete"', false)
            ->assertSee('value="the-token"', false)
            ->assertSee('value="member@example.com"', false);
    }

    public function test_reset_password_screen_renders_the_modern_surface_when_selected(): void
    {
        config()->set('openpne.surface_mode', 'modern_default');

        $this->get('/reset-password/the-token?email=member@example.com')
            ->assertStatus(200)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/reset-password')
                ->where('token', 'the-token')
                ->where('email', 'member@example.com')
            );
    }

    public function test_openpne3_password_recovery_urls_redirect_to_the_request_form(): void
    {
        $this->get('/opAuthMailAddress/passwordRecovery')->assertRedirect('/forgot-password');
        $this->get('/opAuthMailAddress/passwordRecoveryComplete')->assertRedirect('/forgot-password');
    }

    public function test_reset_link_is_sent_to_a_known_member(): void
    {
        Notification::fake();
        $member = Member::factory()->create();

        $this->post('/forgot-password', ['email' => $member->email])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('passwords.neutral'));

        Notification::assertSentTo($member, ResetPasswordNotification::class);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $member->email]);
    }

    public function test_a_member_whose_address_has_misplaced_dots_resets_the_password(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        foreach (['a..b@example.test', 'a.@example.test', '.a@example.test'] as $address) {
            $member = Member::factory()->create();
            DB::table('members')->where('id', $member->id)->update(['email' => $address]);
            Notification::fake();

            $this->post('/forgot-password', ['email' => Str::upper($address)])
                ->assertSessionHasNoErrors()
                ->assertSessionHas('status', __('passwords.neutral'));
            $this->assertDatabaseHas('password_reset_tokens', ['email' => $address]);
            $token = null;
            Notification::assertSentTo($member, ResetPasswordNotification::class, function (ResetPasswordNotification $sent) use (&$token): bool {
                $token = $sent->token;

                return true;
            });
            $this->get(route('password.reset', ['token' => $token, 'email' => $address]))->assertOk()->assertSee("value=\"{$address}\"", false);
            $this->post('/reset-password', $this->form($member->fresh(), $token, 'new-secret-password'))
                ->assertSessionHasNoErrors()->assertRedirect('/login');

            $this->assertTrue(Hash::check('new-secret-password', $member->fresh()->password));
            $this->assertSame($address, $member->fresh()->email);
            $this->assertDatabaseMissing('password_reset_tokens', ['email' => $address]);
        }
    }

    public function test_an_unknown_address_with_misplaced_dots_gets_the_same_neutral_reply(): void
    {
        Notification::fake();

        $this->post('/forgot-password', ['email' => 'no..one@example.test'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('passwords.neutral'));

        Notification::assertNothingSent();
    }

    public function test_the_reset_forms_refuse_what_no_mail_can_be_sent_to(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach (['taro. yamada@example.com', 'a..b', 'a,b@example.test', '', ['a..b@example.test']] as $email) {
            $this->post('/forgot-password', ['email' => $email])->assertSessionHasErrors('email');
            $this->post('/reset-password', ['token' => 'x', 'email' => $email, 'password' => 'x'])->assertSessionHasErrors('email');
        }
    }

    public function test_an_unknown_email_gets_the_same_neutral_reply_with_no_mail(): void
    {
        // Enumeration-safety: identical neutral status and no validation error, so the response is
        // indistinguishable from the known-member case above — only the mail (none) differs.
        Notification::fake();

        $this->post('/forgot-password', ['email' => 'stranger@example.com'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('passwords.neutral'));

        Notification::assertNothingSent();
    }

    public function test_the_neutral_reply_returns_to_the_request_form_whatever_the_referer(): void
    {
        $this->from('https://elsewhere.example/page')->post('/forgot-password', ['email' => 'stranger@example.com'])
            ->assertRedirect('/forgot-password');
    }

    public function test_the_reset_notification_is_queued(): void
    {
        // Queued so a known address does not pay a synchronous SMTP send (a timing oracle).
        $this->assertInstanceOf(ShouldQueue::class, new ResetPasswordNotification('token', 'en'));
    }

    public function test_forgot_password_is_rate_limited_per_ip(): void
    {
        Notification::fake();

        // Distinct addresses, so the broker's per-email throttle never trips — only the per-IP limit.
        for ($i = 0; $i < 5; $i++) {
            $this->post('/forgot-password', ['email' => "user{$i}@example.com"])->assertStatus(302);
        }

        $this->post('/forgot-password', ['email' => 'user5@example.com'])->assertStatus(429);
    }

    public function test_reset_password_post_is_rate_limited_per_ip(): void
    {
        $payload = ['token' => 'x', 'email' => 'a@example.com', 'password' => 'x', 'password_confirmation' => 'x'];

        for ($i = 0; $i < 5; $i++) {
            $this->post('/reset-password', $payload)->assertStatus(302);
        }

        $this->post('/reset-password', $payload)->assertStatus(429);
    }

    public function test_password_can_be_reset_with_a_valid_token(): void
    {
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);

        $response = $this->post('/reset-password', [
            'token' => $token,
            'email' => $member->email,
            'password' => 'new-secret-password',
            'password_confirmation' => 'new-secret-password',
        ]);

        $response->assertSessionHasNoErrors();

        $fresh = $member->fresh();
        $this->assertTrue(Hash::check('new-secret-password', $fresh->password));
        // Fortify rotates the remember token after a reset; the member model names no such column.
        $this->assertNull($fresh->getAttributes()['remember_token']);
    }

    public function test_reset_purges_the_members_database_sessions(): void
    {
        // On the database session driver the reset deletes the member's server-side sessions outright,
        // so another device's logged-in session cannot survive (auth.session is only the fallback).
        config()->set('session.driver', 'database');
        $member = Member::factory()->create();
        DB::table('sessions')->insert([
            'id' => 'other-device-session',
            'user_id' => $member->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'agent',
            'payload' => 'x',
            'last_activity' => 1700000000,
        ]);

        app(ResetMemberPassword::class)->reset($member, [
            'token' => Password::broker('members')->createToken($member),
            'password' => 'new-secret-password',
            'password_confirmation' => 'new-secret-password',
        ]);

        $this->assertDatabaseMissing('sessions', ['id' => 'other-device-session']);
    }

    public function test_reset_is_rejected_with_an_invalid_token(): void
    {
        $member = Member::factory()->create();
        $original = $member->password;

        $this->post('/reset-password', [
            'token' => 'not-a-real-token',
            'email' => $member->email,
            'password' => 'new-secret-password',
            'password_confirmation' => 'new-secret-password',
        ])->assertSessionHasErrors('email');

        $this->assertSame($original, $member->fresh()->password);
    }

    public function test_a_refused_reset_returns_to_its_form_which_the_session_does_not_record(): void
    {
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);
        $url = route('password.reset', ['token' => $token, 'email' => $member->email]);
        $this->get('/login')->assertOk();

        $this->get($url)->assertOk()->assertHeader('Cache-Control', NoStore::HEADER);
        $this->assertSame(url('/login'), session()->previousUrl());

        $this->post('/reset-password', $this->form($member, $token, 'short'))
            ->assertRedirect($url)->assertSessionHasErrors('password');
        $this->post('/reset-password', $this->form($member, 'not-a-real-token', 'new-secret-password'))
            ->assertRedirect(route('password.reset', ['token' => 'not-a-real-token', 'email' => $member->email]))
            ->assertSessionHasErrors(['email' => __(Password::INVALID_TOKEN)])
            ->assertSessionHasInput('email', $member->email);
        $this->assertFalse(session()->hasOldInput('token'));
        $this->post('/reset-password', ['email' => $member->email])->assertRedirect('/forgot-password');
        $this->postJson('/reset-password', $this->form($member, 'not-a-real-token', 'new-secret-password'))
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    /** @return array<string, string> */
    private function form(Member $member, string $token, string $password): array
    {
        return ['token' => $token, 'email' => $member->email, 'password' => $password, 'password_confirmation' => $password];
    }

    /** Runs $write once, just before the reset takes the member's row. */
    private function beforeTheWrite(callable $write): void
    {
        $done = false;
        DB::connection()->beforeStartingTransaction(function () use (&$done, $write): void {
            if (! $done) {
                $done = true;
                $write();
            }
        });
    }

    public function test_a_reset_completes_when_its_alert_cannot_be_queued(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.table' => 'no_such_table']);
        Exceptions::fake();
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);

        $this->post('/reset-password', $this->form($member, $token, 'new-secret-password'))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        Exceptions::assertReported(QueryException::class);
        $this->assertTrue(Hash::check('new-secret-password', $member->fresh()->password));
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_a_link_is_spent_with_the_password_it_sets(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);
        Event::listen(PasswordReset::class, fn () => throw new RuntimeException('A later step failed.'));

        $this->post('/reset-password', $this->form($member, $token, 'new-secret-password'))->assertStatus(500);

        $this->assertTrue(Hash::check('new-secret-password', $member->fresh()->password));
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_a_failed_password_write_keeps_the_link(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);
        $failing = true;
        Member::updating(function () use (&$failing): void {
            if ($failing) {
                throw new RuntimeException('The write failed.');
            }
        });

        $this->post('/reset-password', $this->form($member, $token, 'new-secret-password'))->assertStatus(500);
        $this->assertTrue(Hash::check('password', $member->fresh()->password));

        $failing = false;
        $this->post('/reset-password', $this->form($member, $token, 'new-secret-password'))->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('new-secret-password', $member->fresh()->password));
    }

    public function test_a_link_spent_before_the_write_changes_nothing(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);
        $this->beforeTheWrite(fn () => Password::broker('members')->deleteToken($member));

        $this->post('/reset-password', $this->form($member, $token, 'new-secret-password'))
            ->assertSessionHasErrors(['email' => __(Password::INVALID_TOKEN)]);

        $this->assertTrue(Hash::check('password', $member->fresh()->password));
        Notification::assertNothingSent();
    }

    public function test_a_link_replaced_before_the_write_changes_nothing_and_leaves_the_newer_one(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);
        $newer = null;
        $this->beforeTheWrite(function () use ($member, &$newer): void {
            $newer = Password::broker('members')->createToken($member);
        });

        $this->post('/reset-password', $this->form($member, $token, 'new-secret-password'))->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('password', $member->fresh()->password));
        $this->assertTrue(Password::broker('members')->tokenExists($member, $newer));
    }

    public function test_an_address_changed_before_the_write_changes_nothing(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);
        $form = $this->form($member, $token, 'new-secret-password');
        $this->beforeTheWrite(fn () => DB::table('members')->where('id', $member->id)->update(['email' => 'moved@example.com']));

        $this->post('/reset-password', $form)->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check('password', $member->fresh()->password));
    }

    public function test_reset_ends_a_pending_email_change(): void
    {
        // A reset answers a possible compromise, so it must also end any pending email change (an
        // attacker who requested one before the reset would otherwise still hold a live token).
        $member = Member::factory()->create();
        EmailChangeRequest::create([
            'member_id' => $member->id, 'new_email' => 'pending@example.com',
            'token' => hash('sha256', str_repeat('e', 40)), 'created_at' => now(),
        ]);

        app(ResetMemberPassword::class)->reset($member, [
            'token' => Password::broker('members')->createToken($member),
            'password' => 'new-secret-password',
            'password_confirmation' => 'new-secret-password',
        ]);

        $this->assertFalse(EmailChangeRequest::where('member_id', $member->id)->firstOrFail()->isLiveFor($member->fresh()));
    }

    public function test_a_refused_reset_does_not_tell_whether_the_address_has_an_account(): void
    {
        $member = Member::factory()->create();
        $refusal = function (string $email): string {
            $this->post('/reset-password', ['token' => 'made-up', 'email' => $email, 'password' => 'correct-horse-battery-1', 'password_confirmation' => 'correct-horse-battery-1'])
                ->assertSessionHasErrors('email');

            return session('errors')->first('email');
        };

        $this->assertSame($refusal($member->email), $refusal('nobody@example.com'));
    }

    public function test_a_token_that_is_not_text_is_refused_by_the_form_for_every_address(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $this->post('/forgot-password', ['email' => $member->email]);

        foreach ([$member->email, 'nobody@example.com'] as $email) {
            $this->post('/reset-password', ['token' => ['a'], 'email' => $email, 'password' => 'correct-horse-battery-1', 'password_confirmation' => 'correct-horse-battery-1'])
                ->assertRedirect(route('password.request'))->assertSessionHasErrors('token');
        }
    }

    public function test_a_second_request_at_the_same_moment_is_answered_like_the_first(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $raced = false;
        DB::beforeExecuting(function (string $sql) use (&$raced, $member): void {
            if (! $raced && preg_match('/^insert into .password_reset_tokens/', $sql) === 1) {
                $raced = true;
                DB::table('password_reset_tokens')->insert(['email' => $member->email, 'token' => 'of the other request', 'created_at' => now()]);
            }
        });

        $this->post('/forgot-password', ['email' => $member->email])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertTrue($raced);
        $this->assertNotSame('of the other request', DB::table('password_reset_tokens')->where('email', $member->email)->sole()->token);
    }

    public function test_a_password_change_while_signed_in_ends_the_link_asked_for_before(): void
    {
        $member = Member::factory()->create();
        $token = Password::broker()->createToken($member);

        $this->logInMember($member)->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'a-password-of-my-own',
            'password_confirmation' => 'a-password-of-my-own',
        ])->assertRedirect();

        $this->assertTrue(Hash::check('a-password-of-my-own', $member->refresh()->password));
        $this->assertFalse(Password::broker()->tokenExists($member, $token));
    }

    public function test_a_withdrawal_takes_the_link_of_the_address_with_it(): void
    {
        Member::factory()->create();
        $member = Member::factory()->create();
        $token = Password::broker()->createToken($member);

        app(WithdrawMember::class)($member);

        $next = Member::factory()->create(['email' => $member->email]);
        $this->assertFalse(Password::broker()->tokenExists($next, $token));
    }
}
