<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthCodeBudget;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthTargetGone;
use App\Features\AiAccount\Actions\DeleteAiAccount;
use App\Features\Member\Actions\DeleteMemberPasskey;
use App\Features\Member\ReauthPasskeyController;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class ReauthOperationCheckTest extends TestCase
{
    use CapturesSecurityLog, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        // Reserve id 1 as the un-withdrawable primary member.
        Member::factory()->create(['id' => 1]);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        config(['openpne.surface_mode' => 'classic_only']);
    }

    private function withTotp(Member $member): Member
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function passkey(Member $member, string $name = 'phone'): Passkey
    {
        return $member->passkeys()->create(['name' => $name, 'credential_id' => Str::random(20), 'credential' => []]);
    }

    /** @return list<string> */
    private function recoveryCodes(Member $member): array
    {
        app(GenerateNewRecoveryCodes::class)($member);

        return $member->fresh()->recoveryCodes();
    }

    private function otp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->two_factor_secret));
    }

    /**
     * Each operation as Classic reaches it: the check page, then its form, which sends the proof to the operation.
     *
     * @return array<string, array{\Closure(self): array{Member, string, string, array<string, string>, \Closure(Member): bool}}>
     */
    public static function operations(): array
    {
        return [
            'authenticator removal' => [function (self $test): array {
                $member = $test->withTotp(Member::factory()->create());

                return [$member, '/member/reauth/mfa-disable', '/member/config/mfa/disable', ['code' => $test->otp($member)],
                    fn (Member $fresh): bool => ! $fresh->hasEnabledTwoFactorAuthentication()];
            }],
            'new recovery codes' => [function (self $test): array {
                $member = $test->withTotp(Member::factory()->create());
                $old = $test->recoveryCodes($member);

                return [$member, '/member/reauth/mfa-recovery-codes', '/member/config/mfa/recovery-codes', ['code' => $test->otp($member)],
                    fn (Member $fresh): bool => array_intersect($old, $fresh->recoveryCodes()) === []];
            }],
            'passkey removal' => [function (self $test): array {
                $member = Member::factory()->create();
                $passkey = $test->passkey($member);
                $codes = $test->recoveryCodes($member);

                return [$member, "/member/reauth/passkey-remove?subject={$passkey->getKey()}&method=recovery", "/member/config/passkeys/{$passkey->getKey()}",
                    ['_method' => 'DELETE', 'recovery_code' => $codes[0]], fn (Member $fresh): bool => ! $fresh->passkeys()->exists()];
            }],
            'ai account deletion' => [function (self $test): array {
                $owner = Member::factory()->create();
                $aiAccount = Member::factory()->aiAccount($owner)->create();

                return [$owner, "/member/reauth/ai-account-delete?subject={$aiAccount->getKey()}", "/member/config/ai/{$aiAccount->getKey()}/delete", [],
                    fn (Member $fresh): bool => Member::query()->whereKey($aiAccount->getKey())->doesntExist()];
            }],
        ];
    }

    /** @param \Closure(self): array{Member, string, string, array<string, string>, \Closure(Member): bool} $make */
    #[DataProvider('operations')]
    public function test_classic_sends_the_check_to_the_operation_and_a_refusal_returns_to_the_check(\Closure $make): void
    {
        [$member, $check, $operation, $proof, $done] = $make($this);
        $this->logInMember($member);

        $this->get($check)->assertOk()
            ->assertSee('action="'.url($operation).'"', false)
            ->assertDontSee('name="method"', false);

        $this->from($check)->post($operation, ['current_password' => 'wrong-password'] + $proof)
            ->assertRedirect($check)
            ->assertSessionHasErrors('current_password');
        $this->assertFalse($done($member->fresh()));

        $this->from($check)->post($operation, ['current_password' => 'password'] + $proof)->assertRedirect();
        $this->assertTrue($done($member->fresh()));
    }

    public function test_the_check_page_for_a_passkey_already_gone_says_so_and_offers_nothing(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->passkey($member);
        $other = $this->passkey(Member::factory()->create());
        $this->logInMember($member);

        $this->get("/member/reauth/passkey-remove?subject={$other->getKey()}")->assertNotFound()
            ->assertSee(__('This has already been deleted.'))
            ->assertDontSee('name="current_password"', false);
        $this->get("/member/reauth/passkey-remove?subject=0{$passkey->getKey()}")->assertNotFound();
        $this->get("/member/reauth/passkey-remove?subject={$passkey->getKey()}")->assertOk()
            ->assertSee(__('You are removing the passkey ":name". You will sign in with your password from now on.', ['name' => 'phone']));
    }

    public function test_a_target_gone_before_the_proof_was_checked_spends_none_of_it_and_logs_nothing(): void
    {
        $this->captureSecurityLog();
        $member = $this->withTotp(Member::factory()->create());
        $passkey = $this->passkey($member);
        $codes = $this->recoveryCodes($member);
        $this->logInMember($member);
        $id = $passkey->getKey();
        $passkey->delete();

        $this->delete("/member/config/passkeys/{$id}", ['current_password' => 'password', 'recovery_code' => $codes[0]])->assertNotFound();

        $this->assertContains($codes[0], $member->fresh()->recoveryCodes());
        $this->assertSame([], $this->securityRecords('passkey.removed'));

        // A passkey proof for that target stays unspent too.
        $kept = $this->passkey($member, 'laptop');
        PasskeyProof::issue(app('session.store'), $member, ReauthPurpose::PasskeyRemove, (string) $id);
        $this->delete("/member/config/passkeys/{$id}")->assertNotFound();
        $this->assertTrue(PasskeyProof::stands(app('session.store'), $member, ReauthPurpose::PasskeyRemove, (string) $id));
        $this->assertTrue($kept->exists());
    }

    /** @return array<string, array{\Closure(self, Member): array{string, string}}> */
    public static function goneTargets(): array
    {
        return [
            'passkey removal' => [function (self $test, Member $member): array {
                $passkey = $test->passkey($member);
                $id = $passkey->getKey();
                $passkey->delete();

                return ['DELETE', "/member/config/passkeys/{$id}"];
            }],
            'ai account deletion' => [function (self $test, Member $member): array {
                $aiAccount = Member::factory()->aiAccount($member)->create();
                $aiAccount->forceFill(['withdrawal_started_at' => now()])->save();

                return ['POST', "/member/config/ai/{$aiAccount->getKey()}/delete"];
            }],
        ];
    }

    /**
     * The operation answers a gone target with the same 404, so only the wrong password and the code count show the request stopped first.
     *
     * @param  \Closure(self, Member): array{string, string}  $make
     */
    #[DataProvider('goneTargets')]
    public function test_a_gone_target_is_a_404_before_the_password_is_compared_or_a_code_is_counted(\Closure $make): void
    {
        $member = $this->withTotp(Member::factory()->create());
        [$method, $uri] = $make($this, $member);
        $this->logInMember($member);

        $this->call($method, $uri, ['current_password' => 'wrong-password'])->assertNotFound();
        $this->call($method, $uri, ['current_password' => 'password', 'code' => '000000'])->assertNotFound();

        $this->assertNull(Cache::get('reauth-code-failures|'.$member->getKey()));
    }

    public function test_the_actions_find_the_target_before_they_check_the_proof(): void
    {
        $owner = $this->withTotp(Member::factory()->create());
        $codes = $this->recoveryCodes($owner);
        $passkey = $this->passkey($owner);
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $this->logInMember($owner);
        $id = $passkey->getKey();
        $passkey->delete();

        $this->assertNull(app(DeleteMemberPasskey::class)($owner, $id, ReauthProof::password('password', true, true, null, $codes[0]), app('session.store')));

        // A TOTP code's replay mark sits in the test's array cache, which no transaction rolls back.
        $otp = $this->otp($owner);
        $aiAccount->forceFill(['withdrawal_started_at' => now()])->save();
        try {
            app(DeleteAiAccount::class)($owner, $aiAccount, ReauthProof::password('password', true, true, $otp, null), app('session.store'));
            $this->fail('A deletion already started ran again.');
        } catch (ReauthTargetGone) {
        }

        $this->assertSame($codes, $owner->fresh()->recoveryCodes());
        $this->assertTrue(app(TwoFactorAuthenticationProvider::class)->verify(decrypt($owner->two_factor_secret), $otp));
    }

    public function test_a_passkey_proof_for_one_ai_account_deletes_no_other(): void
    {
        $owner = Member::factory()->create();
        $this->passkey($owner);
        $first = Member::factory()->aiAccount($owner)->create();
        $second = Member::factory()->aiAccount($owner)->create();
        $this->logInMember($owner);

        PasskeyProof::issue(app('session.store'), $owner, ReauthPurpose::AiAccountDelete, (string) $first->getKey());
        $this->post("/member/config/ai/{$second->getKey()}/delete")->assertSessionHasErrors('current_password');
        $this->assertNotNull($second->fresh());

        $this->post("/member/config/ai/{$first->getKey()}/delete")->assertRedirect();
        $this->assertNull($first->fresh());
        $this->assertNull(session(PasskeyProof::SLOT));
    }

    public function test_an_ai_account_whose_deletion_started_is_gone_to_the_check_and_the_operation(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $aiAccount->forceFill(['withdrawal_started_at' => now()])->save();
        $this->logInMember($owner);

        $this->get("/member/reauth/ai-account-delete?subject={$aiAccount->getKey()}")->assertNotFound()
            ->assertSee(__('This has already been deleted.'));
        $this->post("/member/config/ai/{$aiAccount->getKey()}/delete", ['current_password' => 'password'])->assertNotFound();
        $this->assertNotNull($aiAccount->fresh());
    }

    public function test_removing_a_factor_ends_the_grants_it_was_checked_with(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $passkey = $this->passkey($member);
        $codes = $this->recoveryCodes($member);
        $this->logInMember($member);
        $grant = $this->grantFor($member, ReauthPurpose::PasswordChange);

        $this->delete("/member/config/passkeys/{$passkey->getKey()}", ['current_password' => 'password', 'recovery_code' => $codes[0]])->assertRedirect();
        $this->post('/member/config/password', [
            'reauth_grant' => $grant,
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertSessionHasErrors('reauth');

        $grant = $this->grantFor($member->fresh(), ReauthPurpose::PasswordChange);
        $this->post('/member/config/mfa/disable', ['current_password' => 'password', 'recovery_code' => $codes[1]])->assertRedirect();
        $this->assertFalse($member->fresh()->hasEnabledTwoFactorAuthentication());
        $this->post('/member/config/password', [
            'reauth_grant' => $grant,
            'password' => 'a-fresh-strong-password',
            'password_confirmation' => 'a-fresh-strong-password',
        ])->assertSessionHasErrors('reauth');
    }

    public function test_the_last_passkey_and_the_one_in_use_can_be_removed_after_the_check(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->passkey($member);
        $this->logInMember($member);
        $passkey->forceFill(['last_used_at' => now()])->save();

        PasskeyProof::issue(app('session.store'), $member, ReauthPurpose::PasskeyRemove, (string) $passkey->getKey());
        $this->delete("/member/config/passkeys/{$passkey->getKey()}")->assertRedirect();

        $this->assertFalse($member->fresh()->passkeys()->exists());
        $this->assertFalse($member->fresh()->holdsSecondFactor());
        $this->assertAuthenticatedAs($member, 'member');
    }

    public function test_classic_new_recovery_codes_put_the_code_beside_the_passkey(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->passkey($member);
        $this->logInMember($member);

        $this->get('/member/reauth/mfa-recovery-codes')->assertOk()
            ->assertSee('data-passkey-act', false)
            ->assertSee('name="code"', false)
            ->assertSee(route('member.reauth.show', ['purpose' => 'mfa-recovery-codes', 'method' => 'totp']), false)
            ->assertDontSee('method=recovery', false);
    }

    public function test_classic_new_recovery_codes_while_codes_are_paused_say_what_is_missing(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $this->passkey($member);
        $this->recoveryCodes($member);
        Cache::put('reauth-code-failures|'.$member->getKey(), ReauthCodeBudget::MAX_CONSECUTIVE + 1, 60);
        $this->logInMember($member);

        $this->get('/member/reauth/mfa-recovery-codes')->assertOk()
            ->assertSee(__('New recovery codes need an authenticator app code, which is paused after too many wrong ones. Try again tomorrow.'))
            ->assertDontSee('data-passkey-act', false);
    }

    /** A session written back after its logout keeps the login, which the ending still marks as over. */
    public function test_a_passkey_proof_from_a_login_that_has_ended_is_not_spent(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->passkey($member);
        $this->logInMember($member);
        $session = app('session.store');
        PasskeyProof::issue($session, $member, ReauthPurpose::PasskeyRemove, (string) $passkey->getKey());
        $guard = Auth::guard('member');
        ReauthLogin::end((int) $member->getKey(), (string) ReauthLogin::identifier($session), $session->get($guard->signedInAtKey()));

        $this->delete("/member/config/passkeys/{$passkey->getKey()}")->assertSessionHasErrors('current_password');

        $this->assertTrue($passkey->exists());
        $this->assertFalse(PasskeyProof::stands($session, $member, ReauthPurpose::PasskeyRemove, (string) $passkey->getKey()));
    }

    public function test_a_passkey_proof_from_a_login_since_replaced_is_not_spent(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->passkey($member);
        $this->logInMember($member);
        $session = app('session.store');
        PasskeyProof::issue($session, $member, ReauthPurpose::PasskeyRemove, (string) $passkey->getKey());
        $session->put(Auth::guard('member')->loginKeyName(), 'a-later-login');

        $this->delete("/member/config/passkeys/{$passkey->getKey()}")->assertSessionHasErrors('current_password');

        $this->assertTrue($passkey->exists());
    }

    public function test_someone_elses_ai_account_is_named_nowhere_and_starts_no_ceremony(): void
    {
        $member = Member::factory()->create();
        $this->passkey($member);
        $theirs = Member::factory()->aiAccount()->create(['name' => 'Their helper']);
        $this->logInMember($member);

        $this->get("/member/reauth/ai-account-delete?subject={$theirs->getKey()}")->assertNotFound()->assertDontSee('Their helper');
        $this->getJson("/member/reauth/passkey/options?purpose=ai-account-delete&subject={$theirs->getKey()}")->assertNotFound();

        $this->assertFalse(session()->has(ReauthPasskeyController::OPTIONS_SLOT));
    }

    public function test_both_classic_passkey_removal_forms_send_a_delete(): void
    {
        $member = Member::factory()->create();
        $passkey = $this->passkey($member);
        $this->recoveryCodes($member);
        $this->logInMember($member);

        foreach (['passkey', 'recovery'] as $method) {
            $this->get("/member/reauth/passkey-remove?subject={$passkey->getKey()}&method={$method}")->assertOk()
                ->assertSee('<input type="hidden" name="_method" value="DELETE">', false);
        }
    }
}
