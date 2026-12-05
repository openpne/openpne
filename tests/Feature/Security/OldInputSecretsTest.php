<?php

namespace Tests\Feature\Security;

use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Tests\TestCase;

class OldInputSecretsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_step_up_that_fails_on_the_password_flashes_the_other_fields_but_not_the_second_factor(): void
    {
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->logInMember($member->fresh())->from(route('member.config', ['category' => 'mfa']))->post('/member/config/mfa/disable', [
            'current_password' => 'wrong-password',
            'version' => '3',
            'code' => '123456',
            'recovery_code' => 'abcdefghij-klmnopqrst',
        ])->assertSessionHasErrors('current_password')->assertSessionHasInput('version', '3');

        $this->assertFalse(session()->hasOldInput('code'));
        $this->assertFalse(session()->hasOldInput('recovery_code'));
    }

    public function test_an_identity_check_that_fails_flashes_the_method_but_no_secret(): void
    {
        $member = Member::factory()->create();

        $this->logInMember($member)->post('/member/reauth/email-change', [
            'current_password' => 'wrong-password',
            'method' => 'password',
            'code' => '123456',
            'recovery_code' => 'abcdefghij-klmnopqrst',
        ])->assertSessionHasErrors('current_password')->assertSessionHasInput('method', 'password');

        foreach (['current_password', 'code', 'recovery_code'] as $secret) {
            $this->assertFalse(session()->hasOldInput($secret), $secret);
        }
    }

    public function test_a_reset_that_fails_on_the_new_password_flashes_the_email_but_not_the_token(): void
    {
        $member = Member::factory()->create();
        $token = Password::broker('members')->createToken($member);

        $this->post('/reset-password', [
            'token' => $token,
            'email' => $member->email,
            'password' => 'new-secret-password',
            'password_confirmation' => 'does-not-match',
        ])->assertSessionHasErrors('password')->assertSessionHasInput('email', $member->email);

        $this->assertFalse(session()->hasOldInput('token'));
    }
}
