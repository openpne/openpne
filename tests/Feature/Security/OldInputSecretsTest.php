<?php

namespace Tests\Feature\Security;

use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class OldInputSecretsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_step_up_that_fails_on_the_password_flashes_the_other_fields_but_not_the_second_factor(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->from(route('member.config', ['category' => 'email']))->post('/member/config/email', [
            'current_password' => 'wrong-password',
            'new_email' => 'new@example.com',
            'code' => '123456',
            'recovery_code' => 'abcdefghij-klmnopqrst',
        ])->assertSessionHasErrors('current_password')->assertSessionHasInput('new_email', 'new@example.com');

        $this->assertFalse(session()->hasOldInput('code'));
        $this->assertFalse(session()->hasOldInput('recovery_code'));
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
