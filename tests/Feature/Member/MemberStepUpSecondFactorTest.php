<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\VerifyReauthProof;
use App\Features\Member\Actions\EnableMemberMfa;
use App\Features\Member\PasskeyReauth;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\RecordsViteEntries;
use Tests\TestCase;

class MemberStepUpSecondFactorTest extends TestCase
{
    use RecordsViteEntries;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function passkeyHolder(): Member
    {
        $member = Member::factory()->create();
        $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        app(GenerateNewRecoveryCodes::class)($member);

        return $member->fresh();
    }

    private function withTotp(Member $member): Member
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->fresh()->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function otp(Member $member): string
    {
        return app(Google2FA::class)->getCurrentOtp(decrypt($member->fresh()->two_factor_secret));
    }

    public function test_a_passkey_holder_starting_totp_proves_a_second_factor_beside_the_password(): void
    {
        $member = $this->passkeyHolder();
        $codes = $member->recoveryCodes();

        $this->actingAs($member)
            ->post('/member/config/mfa/enable', ['current_password' => 'password'])
            ->assertSessionHasErrors('recovery_code');
        $this->assertNull($member->fresh()->two_factor_secret);

        $this->post('/member/config/mfa/enable', ['current_password' => 'password', 'recovery_code' => $codes[0]])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($member->fresh()->two_factor_secret);
        $this->assertNotContains($codes[0], $member->fresh()->recoveryCodes());
    }

    public function test_a_totp_holder_starting_totp_is_asked_for_the_code_before_being_refused(): void
    {
        $member = $this->withTotp(Member::factory()->create());

        $this->actingAs($member)
            ->post('/member/config/mfa/enable', ['current_password' => 'password'])
            ->assertSessionHasErrors('code');
    }

    public function test_a_lapsed_confirmation_counts_the_pending_code_only_as_the_set_ups(): void
    {
        $member = $this->passkeyHolder();
        $codes = $member->recoveryCodes();
        app(EnableMemberMfa::class)($member);

        $this->actingAs($member)
            ->post('/member/config/mfa/confirm', ['code' => $this->otp($member), 'current_password' => 'password'])
            ->assertSessionHasErrors('recovery_code');
        $this->assertNull($member->fresh()->two_factor_confirmed_at);

        $this->post('/member/config/mfa/confirm', ['code' => $this->otp($member), 'current_password' => 'password', 'recovery_code' => $codes[0]])
            ->assertSessionHasNoErrors();
        $this->assertNotNull($member->fresh()->two_factor_confirmed_at);
        $this->assertNotContains($codes[0], $member->fresh()->recoveryCodes());
    }

    /** The request rules refuse this before the verifier, so the verifier is called directly. */
    public function test_the_verifier_never_takes_a_pending_totp_code_for_the_second_factor(): void
    {
        $member = $this->passkeyHolder();
        $codes = $member->recoveryCodes();
        app(EnableMemberMfa::class)($member);

        try {
            app(VerifyReauthProof::class)($member->fresh(), ReauthProof::password('password', true, false, $this->otp($member), null));
            $this->fail('A pending code proved the step-up.');
        } catch (ValidationException $e) {
            $this->assertSame(['recovery_code'], array_keys($e->errors()));
        }
        $this->assertSame($codes, $member->fresh()->recoveryCodes());
    }

    public function test_cancelling_a_pending_set_up_asks_a_passkey_holder_for_nothing(): void
    {
        $member = $this->passkeyHolder();
        app(EnableMemberMfa::class)($member);

        $this->actingAs($member)->post('/member/config/mfa/disable')->assertSessionHasNoErrors();

        $this->assertNull($member->fresh()->two_factor_secret);
    }

    public function test_a_passkey_gained_after_the_rules_ran_fails_the_password_alone_closed(): void
    {
        $member = Member::factory()->create();
        $this->app->bind(VerifyReauthProof::class, function () use ($member) {
            $member->passkeys()->create(['name' => 'other tab', 'credential_id' => Str::random(20), 'credential' => []]);

            return new VerifyReauthProof;
        });

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password'])
            ->assertSessionHasErrors('current_password');
        $this->assertFalse(PasskeyReauth::isFresh(app('session.store')));
    }

    public function test_totp_removed_beside_a_passkey_after_the_rules_ran_fails_closed(): void
    {
        $member = $this->withTotp($this->passkeyHolder());
        $code = $this->otp($member);
        $this->app->bind(VerifyReauthProof::class, function () use ($member) {
            $member->fresh()->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

            return new VerifyReauthProof;
        });

        $this->actingAs($member)
            ->post('/member/config/passkeys/reauth', ['current_password' => 'password', 'code' => $code])
            ->assertSessionHasErrors('current_password');
        $this->assertFalse(PasskeyReauth::isFresh(app('session.store')));
    }

    /** @return array<string, array{string, bool, bool}> */
    public static function classicHolders(): array
    {
        return [
            'no second factor' => ['none', false, false],
            'passkey only' => ['passkey', false, true],
            'totp' => ['totp', true, false],
        ];
    }

    #[DataProvider('classicHolders')]
    public function test_the_classic_step_up_asks_for_what_the_member_holds(string $holds, bool $asksCode, bool $asksRecoveryCode): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $member = match ($holds) {
            'none' => Member::factory()->create(),
            'passkey' => $this->passkeyHolder(),
            'totp' => $this->withTotp(Member::factory()->create()),
        };

        $page = $this->actingAs($member)->get('/member/config?category=password')->assertOk();

        $asksCode ? $page->assertSee('id="password_change_code"', false) : $page->assertDontSee('id="password_change_code"', false);
        // A TOTP holder's recovery code sits behind the disclosure, a passkey holder's in the rows.
        $asksRecoveryCode
            ? $page->assertSee(__('Enter one of the recovery codes you saved. Each code works once.'))
            : $page->assertDontSee(__('Enter one of the recovery codes you saved. Each code works once.'));
    }

    /** A passkey holder's recovery-code form renders the passkey-only row alone. */
    #[TestWith(['password', false])]
    #[TestWith(['recoveryCodes', true])]
    public function test_a_classic_step_up_form_loads_the_script_that_posts_it_once(string $category, bool $holdsPasskey): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $vite = $this->recordViteEntries();

        $this->actingAs($holdsPasskey ? $this->passkeyHolder() : Member::factory()->create())
            ->get('/member/config?category='.$category)->assertOk()
            ->assertSee('<tr data-reauth-once>', false);

        $this->assertContains('resources/js/reauth-submit-once-classic.ts', $vite->entries);
    }

    public function test_the_classic_confirmation_keeps_the_typed_code_after_a_passkey_proof(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $member = $this->passkeyHolder();
        app(EnableMemberMfa::class)($member);

        $this->actingAs($member)->get('/member/config?category=mfa')->assertOk()
            ->assertSee('data-keeps-code', false)
            ->assertSee('id="mfa_confirm_recovery_code"', false);
    }
}
