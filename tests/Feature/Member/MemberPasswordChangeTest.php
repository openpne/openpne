<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Mcp\McpAbilities;
use App\Models\Member;
use App\Models\ReauthGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class MemberPasswordChangeTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    public function test_a_guest_cannot_post_the_password_change(): void
    {
        $this->post('/member/config/password', [
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertRedirect('/login');
    }

    public function test_changing_the_password_with_a_grant(): void
    {
        // Factory password is 'password'.
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertRedirect(route('member.config', ['category' => 'password']));

        $this->assertTrue(Hash::check('new-secret-pass', $member->fresh()->password));
    }

    public function test_changing_the_password_without_a_grant_starts_the_identity_check_again(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/password', [
            'current_password' => 'password',
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertRedirect(route('member.reauth.show', ['purpose' => 'password-change']))->assertSessionHasErrors('reauth');

        $this->assertTrue(Hash::check('password', $member->fresh()->password));
        $this->assertFalse(session()->hasOldInput());
    }

    public function test_a_used_grant_says_the_password_was_changed_without_changing_it_again(): void
    {
        $member = Member::factory()->create();
        $grant = $this->grantFor($member, ReauthPurpose::PasswordChange);
        $this->actingAs($member)->post('/member/config/password', ['reauth_grant' => $grant, 'password' => 'new-secret-pass', 'password_confirmation' => 'new-secret-pass']);
        $member->refresh();

        // Another password on the same grant is not told apart from a resend: it changes nothing and says what happened.
        $this->post('/member/config/password', ['reauth_grant' => $grant, 'password' => 'another-secret', 'password_confirmation' => 'another-secret'])
            ->assertRedirect(route('member.config', ['category' => 'password']))
            ->assertSessionHas('status', __('Your password was already changed with this identity check.'));

        $this->assertTrue(Hash::check('new-secret-pass', $member->fresh()->password));
    }

    public function test_a_grant_another_login_used_asks_again(): void
    {
        $member = Member::factory()->create();
        $grant = $this->grantFor($member, ReauthPurpose::PasswordChange);
        $this->actingAs($member)->post('/member/config/password', ['reauth_grant' => $grant, 'password' => 'new-secret-pass', 'password_confirmation' => 'new-secret-pass']);
        session()->put(Auth::guard('member')->loginKeyName(), bin2hex(random_bytes(16)));

        $this->post('/member/config/password', ['reauth_grant' => $grant, 'password' => 'another-secret', 'password_confirmation' => 'another-secret'])
            ->assertSessionHasErrors('reauth')
            ->assertSessionMissing('status');

        $this->assertTrue(Hash::check('new-secret-pass', $member->fresh()->password));
    }

    public function test_the_save_is_serialised_per_session(): void
    {
        $this->assertNotNull(Route::getRoutes()->getByName('member.config.password')->locksFor());
    }

    public function test_a_refused_grant_changes_nothing_the_save_would_have(): void
    {
        $member = Member::factory()->create();
        $grant = $this->grantFor($member, ReauthPurpose::PasswordChange);
        ReauthGrant::whereKey($grant)->update(['revoked_at' => now()->getTimestamp()]);
        $ai = Member::factory()->aiAccount($member)->create();
        $ai->createToken(McpAbilities::TOKEN_NAME, [McpAbilities::READ]);
        $generation = (int) $member->fresh()->session_generation;

        $this->actingAs($member)->post('/member/config/password', ['reauth_grant' => $grant, 'password' => 'new-secret-pass', 'password_confirmation' => 'new-secret-pass'])
            ->assertSessionHasErrors('reauth');

        $this->assertTrue(Hash::check('password', $member->fresh()->password));
        $this->assertSame($generation, (int) $member->fresh()->session_generation);
        $this->assertSame(1, $ai->tokens()->count());
    }

    public function test_a_password_change_leaves_no_other_grant_usable(): void
    {
        $member = Member::factory()->create();
        $this->actingAs($member);
        $emailGrant = $this->grantFor($member, ReauthPurpose::EmailChange);

        $this->post('/member/config/password', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange), 'password' => 'new-secret-pass', 'password_confirmation' => 'new-secret-pass'])
            ->assertSessionHasNoErrors();
        $member->refresh();

        $this->post('/member/config/email', ['reauth_grant' => $emailGrant, 'new_email' => 'new@example.com'])->assertSessionHasErrors('reauth');
        $this->assertNull(ReauthGrant::findOrFail($emailGrant)->used_at);
    }

    public function test_changing_the_password_rejects_a_mismatched_confirmation(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'new-secret-pass',
            'password_confirmation' => 'different-pass',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $member->fresh()->password));
    }

    public function test_changing_the_password_rejects_a_too_short_password(): void
    {
        // Shared passwordRules() = Password::default() (min 8).
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $member->fresh()->password));
    }

    public function test_the_current_session_survives_a_password_change(): void
    {
        $member = Member::factory()->create();
        $this->actingAs($member);

        $this->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertRedirect(route('member.config', ['category' => 'password']));

        // The next request reads the row afresh, which the acting instance would otherwise mask.
        $member->refresh();
        $this->get('/member/config')->assertOk();
    }

    public function test_a_modern_password_save_redirects_to_the_bare_config(): void
    {
        // Unlike the instant-apply preferences, the explicit password form keeps its flash on Modern.
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();

        $this->actingAs($member)->post('/member/config/password', [
            'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertRedirect(route('member.config'))->assertSessionHas('status');

        $this->assertTrue(Hash::check('new-secret-pass', $member->fresh()->password));
    }

    public function test_a_device_with_a_stale_password_hash_is_logged_out(): void
    {
        // Changing the hash out of band stands in for another device's change, so the stale session
        // must redirect to login.
        $member = Member::factory()->create();
        $this->actingAs($member)->get('/member/config')->assertOk();

        $member->forceFill(['password' => Hash::make('changed-elsewhere')])->save();

        $this->get('/member/config')->assertRedirect('/login');
    }

    public function test_the_classic_check_leads_to_the_form_that_carries_the_grant(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $member = Member::factory()->create(['email' => 'me@example.com']);
        $this->logInMember($member);
        $this->grantFor($member, ReauthPurpose::EmailChange);

        $this->get('/member/config?category=password')->assertOk()
            ->assertSee('action="'.route('member.reauth.show', ['purpose' => 'password-change']).'"', false)
            ->assertDontSee('name="reauth_grant"', false);
        $this->get(route('member.reauth.show', ['purpose' => 'password-change']))->assertOk()
            ->assertSee(__('Before you change your password, we will confirm it is you.'));

        $this->post('/member/reauth/password-change', ['current_password' => 'password'])
            ->assertRedirect(route('member.config', ['category' => 'password']));
        $grant = ReauthGrant::where('purpose', ReauthPurpose::PasswordChange->value)->sole()->id;

        $this->get('/member/config?category=password')->assertOk()
            ->assertSee('name="reauth_grant" value="'.$grant.'"', false)
            ->assertSee('<input type="email" id="password_change_username" autocomplete="username" value="me@example.com" readonly hidden>', false)
            ->assertSee('id="password" name="password" autocomplete="new-password"', false);
    }
}
