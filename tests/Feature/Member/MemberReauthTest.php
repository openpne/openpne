<?php

namespace Tests\Feature\Member;

use App\Auth\AdminEntry;
use App\Auth\Reauth\VerifyReauthProof;
use App\Features\Member\Actions\DeleteMemberPasskey;
use App\Features\Member\Actions\DisableMemberMfa;
use App\Features\Member\Actions\RegenerateMemberRecoveryCodes;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\ActsAsAdmin;
use Tests\TestCase;

class MemberReauthTest extends TestCase
{
    use ActsAsAdmin;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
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

    private function passkeyFor(Member $member): Passkey
    {
        return Passkey::forceCreate([
            'user_id' => $member->getKey(),
            'name' => 'Test',
            'credential_id' => 'cred-'.$member->getKey(),
            'credential' => [],
        ]);
    }

    /** Counts verifications, since Fortify's replay cache fails any second check of the same code. */
    private function countTotpVerifications(): object
    {
        $inner = app(TwoFactorAuthenticationProvider::class);
        $spy = new class($inner) implements TwoFactorAuthenticationProvider
        {
            public int $calls = 0;

            public function __construct(private readonly TwoFactorAuthenticationProvider $inner) {}

            public function generateSecretKey($secretLength = 16)
            {
                return $this->inner->generateSecretKey($secretLength);
            }

            public function qrCodeUrl($companyName, $companyEmail, $secret)
            {
                return $this->inner->qrCodeUrl($companyName, $companyEmail, $secret);
            }

            public function verify($secret, $code)
            {
                $this->calls++;

                return $this->inner->verify($secret, $code);
            }
        };
        $this->app->instance(TwoFactorAuthenticationProvider::class, $spy);

        return $spy;
    }

    /** @return array<string, array{string, string, bool}> */
    public static function secondFactorOperations(): array
    {
        return [
            'passkey remove' => ['delete', '/member/config/passkeys/{passkey}', true],
            'mfa disable' => ['post', '/member/config/mfa/disable', true],
            'recovery codes' => ['post', '/member/config/mfa/recovery-codes', false],
        ];
    }

    #[DataProvider('secondFactorOperations')]
    public function test_a_confirmed_factor_is_asked_for_with_the_password(string $method, string $uri, bool $recoveryAllowed): void
    {
        $member = $this->memberWithTwoFactor();
        $uri = str_replace('{passkey}', (string) $this->passkeyFor($member)->getKey(), $uri);
        $spy = $this->countTotpVerifications();

        $this->logInMember($member)->{$method}($uri, ['current_password' => 'password'])
            ->assertSessionHasErrors('code');
        $this->logInMember($member)->{$method}($uri, ['current_password' => 'password', 'code' => '000000'])
            ->assertSessionHasErrors('code');
        $this->assertSame(1, $spy->calls);

        // A wrong password stops before the code is looked at, so the code stays usable.
        $otp = $this->currentOtp($member);
        $this->logInMember($member)->{$method}($uri, ['current_password' => 'wrong-password', 'code' => $otp])
            ->assertSessionHasErrors('current_password');
        $this->assertSame(1, $spy->calls);

        $this->logInMember($member)->{$method}($uri, ['current_password' => 'password', 'code' => $otp])
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $spy->calls);
    }

    #[DataProvider('secondFactorOperations')]
    public function test_a_recovery_code_stands_in_only_where_the_operation_allows_it(string $method, string $uri, bool $recoveryAllowed): void
    {
        $member = $this->memberWithTwoFactor();
        $uri = str_replace('{passkey}', (string) $this->passkeyFor($member)->getKey(), $uri);
        $recovery = $member->recoveryCodes()[0];

        $response = $this->logInMember($member)->{$method}($uri, ['current_password' => 'password', 'recovery_code' => $recovery]);

        if (! $recoveryAllowed) {
            $response->assertSessionHasErrors('code');
            $this->assertContains($recovery, $member->fresh()->recoveryCodes());

            return;
        }

        $response->assertSessionHasNoErrors();
        $fresh = $member->fresh();
        if ($fresh->two_factor_recovery_codes === null) {
            $this->assertNull($fresh->two_factor_confirmed_at);

            return;
        }
        $this->assertNotContains($recovery, $fresh->recoveryCodes());
    }

    public function test_regenerating_ignores_a_recovery_code_sent_beside_a_wrong_code(): void
    {
        $member = $this->memberWithTwoFactor();
        $codes = $member->recoveryCodes();

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => '000000', 'recovery_code' => $codes[0]])
            ->assertSessionHasErrors('code');

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    public function test_a_passkey_holder_without_totp_proves_with_a_recovery_code_and_spends_it(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->passkeyFor($member);
        app(GenerateNewRecoveryCodes::class)($member);
        $codes = $member->fresh()->recoveryCodes();

        foreach ([[], ['code' => '123456']] as $without) {
            $this->logInMember($member)
                ->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password'] + $without)
                ->assertSessionHasErrors('recovery_code')
                ->assertSessionDoesntHaveErrors('code');
        }
        $this->assertSame(1, Passkey::count());

        $this->logInMember($member)
            ->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password', 'recovery_code' => $codes[0]])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Passkey::count());
        $this->assertNotContains($codes[0], $member->fresh()->recoveryCodes());
    }

    public function test_a_password_changed_after_the_rule_passed_does_not_prove_the_request(): void
    {
        $member = $this->createAdmin();

        // The rule read the session's instance; the row changes before the verifier locks it.
        $this->app->bind(VerifyReauthProof::class, function () use ($member) {
            $member->fresh()->forceFill(['password' => Hash::make('changed-meanwhile')])->save();

            return new VerifyReauthProof;
        });

        // As on the member operations: the login it signed in with no longer holds.
        $this->logInMember($member)
            ->post(route('member.admin_entry.store'), ['current_password' => 'password'])
            ->assertRedirect('/login');
        $this->assertNull(session(AdminEntry::SESSION_KEY));
    }

    public function test_a_factor_confirmed_after_the_rules_ran_does_not_remove_a_passkey(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->passkeyFor($member);

        // Resolved after the request's rules ran and before the Action locks the member.
        $this->app->resolving(DeleteMemberPasskey::class, function () use ($member): void {
            $row = $member->fresh();
            app(EnableTwoFactorAuthentication::class)($row, force: true);
            $row->forceFill(['two_factor_confirmed_at' => now()])->save();
        });

        app(GenerateNewRecoveryCodes::class)($member);
        $codes = $member->fresh()->recoveryCodes();

        $this->logInMember($member)
            ->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password', 'recovery_code' => $codes[0]])
            ->assertSessionHasErrors('current_password');
        $this->assertSame(1, Passkey::count());
    }

    public function test_removing_a_passkey_that_is_gone_spends_no_recovery_code(): void
    {
        $member = $this->memberWithTwoFactor();
        $codes = $member->recoveryCodes();

        $this->logInMember($member)
            ->delete('/member/config/passkeys/999999', ['current_password' => 'password', 'recovery_code' => $codes[0]])
            ->assertNotFound();

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    public function test_a_password_changed_after_the_rule_passed_does_not_disable_the_factor(): void
    {
        $member = $this->memberWithTwoFactor();
        $otp = $this->currentOtp($member);
        $spy = $this->countTotpVerifications();

        $this->app->bind(DisableMemberMfa::class, function ($app) use ($member) {
            $member->fresh()->forceFill(['password' => Hash::make('changed-meanwhile')])->save();

            return new DisableMemberMfa($app->make(DisableTwoFactorAuthentication::class));
        });

        $this->logInMember($member)
            ->post('/member/config/mfa/disable', ['current_password' => 'password', 'code' => $otp])
            ->assertRedirect('/login');

        $this->assertNotNull($member->fresh()->two_factor_confirmed_at);
        $this->assertSame(0, $spy->calls);
    }

    public function test_a_password_changed_after_the_rule_passed_does_not_regenerate_the_codes(): void
    {
        $member = $this->memberWithTwoFactor();
        $codes = $member->recoveryCodes();

        $this->app->bind(RegenerateMemberRecoveryCodes::class, function ($app) use ($member) {
            $member->fresh()->forceFill(['password' => Hash::make('changed-meanwhile')])->save();

            return new RegenerateMemberRecoveryCodes($app->make(GenerateNewRecoveryCodes::class));
        });

        $this->logInMember($member)
            ->post('/member/config/mfa/recovery-codes', ['current_password' => 'password', 'code' => $this->currentOtp($member)])
            ->assertRedirect('/login');

        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    public function test_the_classic_remove_check_asks_a_totp_member_for_the_code(): void
    {
        $member = $this->memberWithTwoFactor();
        $passkey = $this->passkeyFor($member);

        $this->logInMember($member)->get("/member/reauth/passkey-remove?subject={$passkey->getKey()}&method=totp")
            ->assertOk()
            ->assertSee('id="reauth_code"', false);

        $plain = Member::factory()->create();
        $other = $this->passkeyFor($plain);
        app(GenerateNewRecoveryCodes::class)($plain);
        $this->logInMember($plain)->get("/member/reauth/passkey-remove?subject={$other->getKey()}&method=recovery")
            ->assertOk()
            ->assertSee('id="reauth_recovery_code"', false)
            ->assertDontSee('id="reauth_code"', false);
    }

    public function test_a_classic_code_error_returns_to_the_check_it_was_sent_from(): void
    {
        $member = $this->memberWithTwoFactor();
        $id = $this->passkeyFor($member)->getKey();
        $check = "/member/reauth/passkey-remove?subject={$id}&method=totp";

        $this->logInMember($member)
            ->from($check)
            ->delete("/member/config/passkeys/{$id}", ['current_password' => 'password', 'code' => '000000'])
            ->assertRedirect($check);

        $this->get($check)
            ->assertSeeInOrder(['id="reauth_code"', 'The authenticator app code is incorrect.'], false);
    }
}
