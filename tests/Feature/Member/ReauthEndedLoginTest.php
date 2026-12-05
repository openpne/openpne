<?php

namespace Tests\Feature\Member;

use App\Auth\AdminEntry;
use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\VerifyReauthProof;
use App\Features\AiAccount\Actions\DeleteAiAccount;
use App\Features\Member\Actions\DeleteMemberPasskey;
use App\Features\Member\Actions\DisableMemberMfa;
use App\Features\Member\Actions\RegenerateMemberRecoveryCodes;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\ActsAsAdmin;
use Tests\TestCase;

/** The logout lands after the request passed validation, before its Action locks the member. */
class ReauthEndedLoginTest extends TestCase
{
    use ActsAsAdmin;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
    }

    /** @return array<string, array{string, bool}> */
    public static function operations(): array
    {
        return [
            'recovery codes by passkey' => ['recovery-codes', true],
            'recovery codes by password' => ['recovery-codes', false],
            'mfa disable by passkey' => ['mfa-disable', true],
            'mfa disable by password' => ['mfa-disable', false],
            'passkey remove by passkey' => ['passkey-remove', true],
            'passkey remove by password' => ['passkey-remove', false],
            'ai account delete by passkey' => ['ai-delete', true],
            'ai account delete by password' => ['ai-delete', false],
        ];
    }

    #[DataProvider('operations')]
    public function test_a_login_that_ended_mid_request_changes_nothing(string $operation, bool $viaPasskey): void
    {
        [$before, $after] = $this->send($operation, $viaPasskey, end: true);

        $this->assertSame($before, $after);
        $this->assertGuest('member');
    }

    #[DataProvider('operations')]
    public function test_the_operation_goes_through_while_the_login_holds(string $operation, bool $viaPasskey): void
    {
        [$before, $after] = $this->send($operation, $viaPasskey, end: false);

        $this->assertNotSame($before, $after);
    }

    /** @return array<string, array{bool}> */
    public static function proofs(): array
    {
        return ['by passkey' => [true], 'by password' => [false]];
    }

    #[DataProvider('proofs')]
    public function test_the_admin_entry_is_not_opened_for_a_login_that_ended_mid_request(bool $viaPasskey): void
    {
        $this->assertFalse($this->enter($viaPasskey, end: true));
        $this->assertGuest('member');
    }

    #[DataProvider('proofs')]
    public function test_the_admin_entry_opens_while_the_login_holds(bool $viaPasskey): void
    {
        $this->assertTrue($this->enter($viaPasskey, end: false));
    }

    /** A wrong password: the relogin comes before any rule compares it. */
    public function test_a_login_without_an_identifier_signs_in_again_before_anything_is_verified(): void
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();
        app(GenerateNewRecoveryCodes::class)($member->fresh());
        $member = $member->fresh();
        $codes = $member->recoveryCodes();
        $this->actingAs($member, 'member');

        $code = app(Google2FA::class)->getCurrentOtp(decrypt($member->two_factor_secret));
        $this->post('/member/config/mfa/recovery-codes', ['current_password' => 'wrong', 'code' => $code])
            ->assertRedirect(route('login'));

        $this->assertGuest('member');
        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    /** @return array<string, array{bool}> */
    public static function stamps(): array
    {
        return ['stamped by the entry' => [false], 'stamped by the login' => [true]];
    }

    /** The session keeps the mark, as one saved back by a request that was still running at the logout does. */
    #[DataProvider('stamps')]
    public function test_an_admin_entry_stamped_before_the_login_ended_opens_nothing(bool $byLogin): void
    {
        $admin = $this->createAdmin();
        if ($byLogin) {
            $this->withSession(['url.intended' => url('/admin')]);
            $this->logInMember($admin);
        } else {
            $this->logInMember($admin)->post(route('member.admin_entry.store'), ['current_password' => 'password']);
        }
        $session = app('session.store');
        $this->assertTrue(AdminEntry::provenRecently($session, $admin));

        ReauthLogin::end($admin->id, (string) ReauthLogin::identifier($session), $session->get(Auth::guard('member')->signedInAtKey()));

        $this->assertFalse(AdminEntry::provenRecently($session, $admin));
        $this->get('/admin')->assertRedirect(route('member.admin_entry'));
    }

    private function enter(bool $viaPasskey, bool $end): bool
    {
        $admin = $this->createAdmin();
        $this->logInMember($admin);
        if ($viaPasskey) {
            $admin->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
            PasskeyProof::issue(app('session.store'), $admin, ReauthPurpose::AdminEntry);
        }
        if ($end) {
            $this->endTheLoginWhenResolving(VerifyReauthProof::class, $admin);
        }

        $this->post(route('member.admin_entry.store'), $viaPasskey ? [] : ['current_password' => 'password']);

        return AdminEntry::provenRecently(app('session.store'), $admin);
    }

    private function endTheLoginWhenResolving(string $abstract, Member $member): void
    {
        $this->app->resolving($abstract, function () use ($member): void {
            $session = app('session.store');
            ReauthLogin::end($member->id, (string) ReauthLogin::identifier($session), $session->get(Auth::guard('member')->signedInAtKey()));
        });
    }

    /** @return array{list<mixed>, list<mixed>} */
    private function send(string $operation, bool $viaPasskey, bool $end): array
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();
        $passkey = $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        $member->passkeys()->create(['name' => 'laptop', 'credential_id' => Str::random(20), 'credential' => []]);
        app(GenerateNewRecoveryCodes::class)($member->fresh());
        $ai = Member::factory()->aiAccount($member)->create();
        $member = $member->fresh();
        $this->logInMember($member);

        [$purpose, $subject, $action, $method, $url] = match ($operation) {
            'recovery-codes' => [ReauthPurpose::MfaRecoveryCodes, null, RegenerateMemberRecoveryCodes::class, 'post', '/member/config/mfa/recovery-codes'],
            'mfa-disable' => [ReauthPurpose::MfaDisable, null, DisableMemberMfa::class, 'post', '/member/config/mfa/disable'],
            'passkey-remove' => [ReauthPurpose::PasskeyRemove, (string) $passkey->id, DeleteMemberPasskey::class, 'delete', '/member/config/passkeys/'.$passkey->id],
            'ai-delete' => [ReauthPurpose::AiAccountDelete, (string) $ai->id, DeleteAiAccount::class, 'post', route('member.config.ai.destroy', $ai)],
        };

        $code = app(Google2FA::class)->getCurrentOtp(decrypt($member->two_factor_secret));
        if ($viaPasskey) {
            PasskeyProof::issue(app('session.store'), $member, $purpose, $subject);
            // New recovery codes still take a TOTP holder's code.
            $body = $purpose === ReauthPurpose::MfaRecoveryCodes ? ['code' => $code] : [];
        } else {
            $body = ['current_password' => 'password', 'code' => $code];
        }

        $before = [$member->recoveryCodes(), $member->two_factor_secret, $member->passkeys()->count(), Member::whereKey($ai->id)->exists()];

        if ($end) {
            $this->endTheLoginWhenResolving($action, $member);
            // Fortify's replay cache sits outside the transaction, so a code compared would stay spent.
            $this->mock(TwoFactorAuthenticationProvider::class)->shouldNotReceive('verify');
        }

        $this->{$method}($url, $body);

        $member = $member->fresh();

        return [$before, [$member->recoveryCodes(), $member->two_factor_secret, $member->passkeys()->count(), Member::whereKey($ai->id)->exists()]];
    }
}
