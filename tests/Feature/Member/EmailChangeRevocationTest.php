<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Actions\Fortify\ResetMemberPassword;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\ConfirmEmailChange;
use App\Features\Member\Actions\DisableMemberMfaByAdministrator;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Member\Actions\RequestEmailChange;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Notifications\Member\EmailChangeConfirmationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Passkeys\Passkey;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class EmailChangeRevocationTest extends TestCase
{
    use RefreshDatabase;

    private const RAW = 'tttttttttttttttttttttttttttttttttttttttt';

    private const CANCEL_RAW = 'cccccccccccccccccccccccccccccccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Member::factory()->create(); // the primary member, whose login is never rejected
    }

    /** @return array<string, array{string}> */
    public static function revocations(): array
    {
        return [
            'login rejected' => ['ban'],
            'second factors removed from the admin panel' => ['panel-mfa-removal'],
            'second factors removed from the command line' => ['cli-mfa-removal'],
            'authenticator app turned off' => ['mfa-disable'],
            'authenticator app turned on' => ['mfa-confirm'],
            'first passkey registered' => ['first-passkey'],
            'passkey deleted' => ['passkey-delete'],
            'password changed' => ['password-change'],
            'password reset' => ['password-reset'],
        ];
    }

    /** The preparation itself may revoke, so this shows the change was seeded live. */
    #[DataProvider('revocations')]
    public function test_without_the_revocation_the_prepared_members_link_confirms(string $revocation): void
    {
        $member = $this->prepare($revocation);
        $this->seedPendingChange($member);
        $this->asGuest();

        $this->post('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('Your email address has been changed. Please sign in with your new address.'));
        $this->assertSame('pending@example.com', $member->fresh()->email);
    }

    #[DataProvider('revocations')]
    public function test_a_revocation_leaves_the_pending_link_unusable(string $revocation): void
    {
        $member = $this->prepare($revocation);
        $old = $member->email;
        $this->seedPendingChange($member);

        $this->revoke($revocation, $member);
        $this->asGuest();

        $this->get('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('This email-change link is no longer valid.'));
        $this->post('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('This email-change link is no longer valid.'));
        $this->get('/member/config/email/cancel/'.self::CANCEL_RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('This email-change link is no longer valid.'));
        $this->assertSame($old, $member->fresh()->email);
    }

    public function test_lifting_the_ban_does_not_bring_the_link_back(): void
    {
        $member = Member::factory()->create();
        $old = $member->email;
        $this->seedPendingChange($member);

        $administrator = Member::factory()->administrator()->create();
        app(RejectMemberLogin::class)($member, $administrator);
        app(AllowMemberLogin::class)($member->fresh(), $administrator);

        $this->post('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('This email-change link is no longer valid.'));
        $this->assertSame($old, $member->fresh()->email);
    }

    public function test_a_revocation_committed_after_the_link_was_looked_up_refuses_the_confirmation(): void
    {
        $member = Member::factory()->create();
        $old = $member->email;
        $this->seedPendingChange($member);
        $pending = EmailChangeRequest::where('member_id', $member->getKey())->firstOrFail();

        app(RejectMemberLogin::class)($member, Member::factory()->administrator()->create());

        $this->assertNull(app(ConfirmEmailChange::class)($pending));
        $this->assertSame($old, $member->fresh()->email);
    }

    public function test_a_resent_request_is_not_answered_as_pending_once_a_revocation_ended_it(): void
    {
        $member = Member::factory()->create();
        $this->seedPendingChange($member);
        // The instance the request authenticated with, read before the revocation.
        $authenticated = Member::findOrFail($member->getKey());
        $this->assertTrue(app(RequestEmailChange::class)->pendingTo($authenticated, 'pending@example.com'));

        app(RejectMemberLogin::class)($member, Member::factory()->administrator()->create());

        $this->assertFalse(app(RequestEmailChange::class)->pendingTo($authenticated, 'pending@example.com'));
    }

    public function test_a_change_requested_again_after_a_revocation_confirms(): void
    {
        $member = Member::factory()->create();
        $this->seedPendingChange($member);
        $administrator = Member::factory()->administrator()->create();
        app(RejectMemberLogin::class)($member, $administrator);
        app(AllowMemberLogin::class)($member->fresh(), $administrator);

        $this->logInMember($member->fresh())->post('/member/config/email', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange),
            'new_email' => 'again@example.com',
        ])->assertRedirect(route('member.config', ['category' => 'email']));
        $raw = null;
        Notification::assertSentOnDemand(EmailChangeConfirmationNotification::class, function (EmailChangeConfirmationNotification $notification) use (&$raw): bool {
            $raw = $notification->rawToken;

            return true;
        });
        $this->asGuest();

        $this->post('/member/config/email/confirm/'.$raw)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('Your email address has been changed. Please sign in with your new address.'));
        $this->assertSame('again@example.com', $member->fresh()->email);
    }

    public function test_a_change_that_ends_no_session_leaves_the_link_usable(): void
    {
        $member = $this->memberWithTwoFactor();
        $this->seedPendingChange($member);

        // Regenerating the recovery codes leaves the factor, and so every session, as it was.
        $this->logInMember($member)->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertRedirect();
        $this->asGuest();

        $this->post('/member/config/email/confirm/'.self::RAW)->assertRedirect(route('login'))
            ->assertSessionHas('status', __('Your email address has been changed. Please sign in with your new address.'));
        $this->assertSame('pending@example.com', $member->fresh()->email);
    }

    private function prepare(string $revocation): Member
    {
        return match ($revocation) {
            'panel-mfa-removal', 'cli-mfa-removal', 'mfa-disable' => $this->memberWithTwoFactor(),
            'passkey-delete' => $this->memberWithPasskey(),
            default => Member::factory()->create(),
        };
    }

    private function revoke(string $revocation, Member $member): void
    {
        match ($revocation) {
            'ban' => app(RejectMemberLogin::class)($member, Member::factory()->administrator()->create()),
            'panel-mfa-removal' => app(DisableMemberMfaByAdministrator::class)($member, Member::factory()->administrator()->create()),
            'cli-mfa-removal' => $this->artisan('openpne:member:disable-mfa', ['email' => $member->email])->assertSuccessful(),
            'mfa-disable' => $this->logInMember($member)
                ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
                ->assertRedirect('/member/config?category=mfa'),
            'mfa-confirm' => $this->confirmAuthenticatorApp($member),
            'first-passkey' => $this->registerPasskey($member),
            'passkey-delete' => $this->logInMember($member)
                ->delete('/member/config/passkeys/'.Passkey::where('user_id', $member->getKey())->value('id'), [
                    'current_password' => 'password', 'recovery_code' => $member->fresh()->recoveryCodes()[0],
                ])
                ->assertRedirect('/member/config?category=passkey'),
            'password-change' => $this->logInMember($member)->post('/member/config/password', [
                'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
                'password' => 'a-fresh-strong-password',
                'password_confirmation' => 'a-fresh-strong-password',
            ])->assertRedirect(route('member.config', ['category' => 'password'])),
            'password-reset' => app(ResetMemberPassword::class)->reset($member, [
                'password' => 'a-fresh-strong-password',
                'password_confirmation' => 'a-fresh-strong-password',
            ]),
        };
    }

    private function seedPendingChange(Member $member): void
    {
        EmailChangeRequest::create([
            'member_id' => $member->getKey(), 'member_session_generation' => $member->fresh()->session_generation, 'new_email' => 'pending@example.com',
            'token' => hash('sha256', self::RAW), 'cancel_token' => hash('sha256', self::CANCEL_RAW), 'created_at' => now(),
        ]);
    }

    private function asGuest(): void
    {
        $this->flushSession();
        $this->freshRequestState();
    }

    private function memberWithTwoFactor(): Member
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function memberWithPasskey(): Member
    {
        $member = Member::factory()->create();
        $this->registerPasskey($member);
        $this->asGuest();

        return $member->fresh();
    }

    private function currentOtp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->fresh()->two_factor_secret));
    }

    private function confirmAuthenticatorApp(Member $member): void
    {
        $grant = $this->logInMember($member)->postJson('/member/reauth/mfa-setup', ['current_password' => 'password', 'subject' => '0'])
            ->assertCreated()->json('grant');

        $this->post('/member/config/mfa/confirm', ['code' => $this->currentOtp($member), 'reauth_grant' => $grant])
            ->assertRedirect('/member/config?category=recoveryCodes');
    }

    private function registerPasskey(Member $member): void
    {
        $reply = $this->logInMember($member)->postJson('/member/reauth/passkey-add', ['current_password' => 'password'])->assertCreated();

        $this->postJson('/member/config/passkeys', [
            'credential' => FakeAuthenticator::forApp()->attest((array) $reply->json('options')),
            'reauth_grant' => $reply->json('grant'),
        ])->assertOk();
    }
}
