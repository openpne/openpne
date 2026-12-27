<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Actions\Fortify\ResetMemberPassword;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\AdministratorMfaResult;
use App\Features\Member\Actions\DisableMemberMfaByAdministrator;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use App\Notifications\Member\MfaDisabledNotification;
use App\Notifications\Member\MfaEnabledNotification;
use App\Notifications\Member\PasskeyRegisteredNotification;
use App\Notifications\Member\PasskeyRemovedNotification;
use App\Notifications\Member\PasswordChangedNotification;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PragmaRX\Google2FA\Google2FA;
use RuntimeException;
use Tests\Concerns\CapturesSecurityLog;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class SecurityChangeNotificationTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->captureSecurityLog();
    }

    private function memberWithTwoFactor(): Member
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function currentOtp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->two_factor_secret));
    }

    public function test_changing_the_password_notifies_the_member(): void
    {
        Notification::fake();
        $member = Member::factory()->create();

        $this->logInMember($member)->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertSessionHasNoErrors();

        Notification::assertSentTo(
            $member,
            PasswordChangedNotification::class,
            fn (PasswordChangedNotification $n, array $channels) => $channels === ['mail'],
        );

        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('password.changed')['member_id']);
    }

    public function test_resetting_a_forgotten_password_notifies_the_member(): void
    {
        Notification::fake();
        $member = Member::factory()->create();

        app(ResetMemberPassword::class)->reset($member, [
            'token' => Password::broker('members')->createToken($member),
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ]);

        Notification::assertSentTo($member, PasswordChangedNotification::class);
    }

    public function test_enabling_two_factor_notifies_the_member(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $grant = $this->logInMember($member)->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])->assertCreated()->json('grant');

        $this->post('/member/config/mfa/confirm', ['code' => $this->currentOtp($member->fresh()), 'reauth_grant' => $grant]);

        Notification::assertSentOnDemand(MfaEnabledNotification::class, fn ($n, array $channels, object $to) => $channels === ['mail'] && $to->routes === ['mail' => $member->email]);
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('mfa.enabled')['member_id']);
    }

    public function test_disabling_a_live_factor_notifies_the_member(): void
    {
        Notification::fake();
        $member = $this->memberWithTwoFactor();

        $this->logInMember($member)->post('/member/config/mfa/disable', [
            'current_password' => 'password',
            'code' => $this->currentOtp($member),
        ]);

        Notification::assertSentTo($member, MfaDisabledNotification::class);
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('mfa.disabled')['member_id']);
    }

    public function test_disabling_with_a_recovery_code_logs_its_use_and_the_disable(): void
    {
        Notification::fake();
        $member = $this->memberWithTwoFactor();
        $recovery = $member->recoveryCodes()[0];

        $this->logInMember($member)->post('/member/config/mfa/disable', [
            'current_password' => 'password',
            'recovery_code' => $recovery,
        ]);

        Notification::assertSentTo($member, MfaDisabledNotification::class);
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('mfa.recovery_code_used')['member_id']);
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('mfa.disabled')['member_id']);
    }

    public function test_registering_and_removing_a_passkey_notify_the_member(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $authenticator = FakeAuthenticator::forApp();

        $reply = $this->logInMember($member)->postJson('/member/reauth/passkey-add', ['current_password' => 'password'])->assertCreated();
        $this->postJson('/member/config/passkeys', ['name' => 'phone', 'credential' => $authenticator->attest((array) $reply->json('options')), 'reauth_grant' => $reply->json('grant')])
            ->assertOk();

        Notification::assertSentOnDemand(PasskeyRegisteredNotification::class, fn ($n, array $channels, object $to) => $channels === ['mail'] && $to->routes === ['mail' => $member->email]);
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('passkey.registered')['member_id']);

        $passkey = Passkey::where('credential_id', $authenticator->credentialId())->firstOrFail();
        $this->logInMember($member)->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password', 'recovery_code' => $member->fresh()->recoveryCodes()[0]]);

        Notification::assertSentTo($member, PasskeyRemovedNotification::class, fn ($n, array $channels) => $channels === ['mail']);
        $this->assertSame((string) $member->getKey(), $this->assertOneSecurityEvent('passkey.removed')['member_id']);
    }

    public function test_a_change_answers_as_made_when_its_mail_cannot_be_queued(): void
    {
        Exceptions::fake();
        $this->app->instance(Dispatcher::class, new class implements Dispatcher
        {
            public function send($notifiables, $notification): void
            {
                throw new RuntimeException($notification::class);
            }

            public function sendNow($notifiables, $notification, ?array $channels = null): void
            {
                $this->send($notifiables, $notification);
            }
        });

        $member = Member::factory()->create();
        $authenticator = FakeAuthenticator::forApp();
        $reply = $this->logInMember($member)->postJson('/member/reauth/passkey-add', ['current_password' => 'password'])->assertCreated();
        $this->postJson('/member/config/passkeys', ['credential' => $authenticator->attest((array) $reply->json('options')), 'reauth_grant' => $reply->json('grant')])->assertOk();

        $passkey = Passkey::where('credential_id', $authenticator->credentialId())->firstOrFail();
        $this->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password', 'recovery_code' => $member->fresh()->recoveryCodes()[0]])
            ->assertSessionHas('status');

        $member = Member::factory()->create();
        $grant = $this->logInMember($member)->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])->assertCreated()->json('grant');
        $this->post('/member/config/mfa/confirm', ['code' => $this->currentOtp($member->fresh()), 'reauth_grant' => $grant])->assertSessionHas('status');

        $member = $this->memberWithTwoFactor();
        $this->logInMember($member)->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $this->currentOtp($member)])->assertSessionHas('status');

        $member = Member::factory()->create();
        $this->logInMember($member)->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertSessionHas('status');

        $member = $this->memberWithTwoFactor();
        $this->assertSame(AdministratorMfaResult::Disabled, app(DisableMemberMfaByAdministrator::class)($member, Member::factory()->administrator()->create()));

        $member = $this->memberWithTwoFactor();
        $this->artisan('openpne:member:disable-mfa', ['member' => $member->email])->assertSuccessful();

        // Signing in from a new browser fails to mail too, so each is looked for by name.
        foreach ([PasskeyRegisteredNotification::class, PasskeyRemovedNotification::class, MfaEnabledNotification::class, MfaDisabledNotification::class, PasswordChangedNotification::class] as $mail) {
            Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === $mail);
        }
    }

    public function test_a_change_is_made_and_told_although_no_log_can_be_written(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        $grant = $this->logInMember($member)->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])->assertCreated()->json('grant');
        config(['logging.default' => 'single', 'logging.channels.single.path' => '/dev/null/laravel.log',
            'logging.channels.security' => ['driver' => 'single', 'path' => '/dev/null/security.log']]);
        Log::forgetChannel('single');
        Log::forgetChannel('security');

        $this->post('/member/config/mfa/confirm', ['code' => $this->currentOtp($member->fresh()), 'reauth_grant' => $grant])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotNull($member->fresh()->two_factor_confirmed_at);
        Notification::assertSentOnDemand(MfaEnabledNotification::class);

        $this->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member->fresh(), ReauthPurpose::PasswordChange),
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertRedirect()->assertSessionHasNoErrors();
        Notification::assertSentTo($member, PasswordChangedNotification::class);

        // Signing out and in are logged as well.
        $this->post('/logout')->assertRedirect();
        $other = Member::factory()->create();
        $this->post('/login', ['email' => $other->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($other);
    }

    public function test_cancelling_a_pending_setup_sends_no_disable_alert(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        // A pending, unconfirmed secret — never protected a login.
        app(EnableTwoFactorAuthentication::class)($member, force: true);

        $this->logInMember($member->fresh())->post('/member/config/mfa/disable', ['current_password' => 'password']);

        Notification::assertNotSentTo($member, MfaDisabledNotification::class);
    }
}
