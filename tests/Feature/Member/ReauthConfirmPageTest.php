<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Auth\Reauth\PasskeyProof;
use App\Auth\Reauth\ReauthCodeBudget;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\MemberConfigCategory;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Models\ReauthGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReauthConfirmPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['openpne.surface_mode' => 'classic_only']);
    }

    private function withTotp(Member $member): Member
    {
        app(EnableTwoFactorAuthentication::class)($member, force: true);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $member->fresh();
    }

    private function withPasskey(Member $member): Member
    {
        $member->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);

        return $member;
    }

    /** @return array<string, array{\Closure(self): Member, string, list<string>}> */
    public static function states(): array
    {
        return [
            'password only' => [fn (self $test) => Member::factory()->create(), 'name="current_password"', []],
            'with an authenticator app' => [fn (self $test) => $test->withTotp(Member::factory()->create()), 'name="code"', ['recovery']],
            'with a passkey' => [fn (self $test) => $test->withPasskey($test->withTotp(Member::factory()->create())), 'data-passkey-grant', ['totp', 'recovery']],
            'no usable method' => [fn (self $test) => Member::factory()->create(['password' => null]), 'There is no way to confirm it is you right now.', []],
        ];
    }

    /**
     * @param  \Closure(self): Member  $make
     * @param  list<string>  $alternatives
     */
    #[DataProvider('states')]
    public function test_the_page_opens_on_the_strongest_method_and_links_the_others(\Closure $make, string $shown, array $alternatives): void
    {
        $this->logInMember($make($this));

        $response = $this->get('/member/reauth/email-change')->assertOk()
            ->assertSee(__('Before you change your email address, we will confirm it is you.'))
            ->assertSee($shown, false);

        foreach (['passkey', 'totp', 'recovery', 'password'] as $method) {
            $link = 'method='.$method.'"';
            in_array($method, $alternatives, true) ? $response->assertSee($link, false) : $response->assertDontSee($link, false);
        }
    }

    #[DataProvider('passwordMethods')]
    public function test_a_password_check_names_the_account_a_password_manager_should_save_under(\Closure $make, string $method): void
    {
        $this->logInMember($make($this));

        $this->get('/member/reauth/email-change?method='.$method)->assertOk()
            ->assertSeeInOrder(['<input type="email" id="reauth_username" autocomplete="username" value="me@example.com" readonly hidden>', 'id="reauth_password"'], false);
    }

    /** @return array<string, array{\Closure(self): Member, string}> */
    public static function passwordMethods(): array
    {
        $member = fn () => Member::factory()->create(['email' => 'me@example.com']);

        return [
            'password only' => [fn (self $test) => $member(), 'password'],
            'with an authenticator app code' => [fn (self $test) => $test->withTotp($member()), 'totp'],
            'with a recovery code' => [fn (self $test) => $test->withTotp($member()), 'recovery'],
        ];
    }

    public function test_the_check_sits_under_the_settings_menu_with_its_category_current(): void
    {
        $this->logInMember(Member::factory()->create());

        $html = $this->get('/member/reauth/email-change')->assertOk()
            ->assertSee(route('member.config', ['category' => 'password']), false)
            ->assertSee('id="LayoutB"', false)
            ->getContent();

        $this->assertSame(1, preg_match('/<li class="current">\s*(.*?)\s*<\/li>/s', (string) $html, $current));
        $this->assertSame(e(MemberConfigCategory::Email->caption()), $current[1]);
    }

    public function test_with_codes_paused_and_none_left_the_page_says_why_there_is_no_method(): void
    {
        $member = $this->withTotp(Member::factory()->create());
        $member->forceFill(['two_factor_recovery_codes' => encrypt(json_encode([]))])->save();
        Cache::put('reauth-code-failures|'.$member->getKey(), ReauthCodeBudget::MAX_CONSECUTIVE + 1, 60);
        $this->logInMember($member);

        $this->get('/member/reauth/email-change')->assertOk()
            ->assertSee(__('There is no way to confirm it is you right now.'))
            ->assertSee(__('Authenticator app codes are paused after too many wrong ones, and no recovery codes are left.'))
            ->assertDontSee('name="current_password"', false);
    }

    public function test_a_method_the_member_cannot_use_falls_back_to_the_strongest(): void
    {
        $this->logInMember($this->withTotp(Member::factory()->create()));

        $this->get('/member/reauth/email-change?method=password')->assertOk()->assertSee('name="code"', false);
        $this->get('/member/reauth/email-change?method=recovery')->assertOk()->assertSee('name="recovery_code"', false);
    }

    public function test_without_javascript_the_check_and_the_save_finish_the_change(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        $this->get(route('member.config', ['category' => 'email']))->assertOk()
            ->assertSee(route('member.reauth.show', ['purpose' => 'email-change']), false)
            ->assertDontSee('name="new_email"', false);

        $this->post('/member/reauth/email-change', ['current_password' => 'password'])
            ->assertRedirect(route('member.config', ['category' => 'email']));
        $grant = (string) ReauthGrant::value('id');
        $this->get(route('member.config', ['category' => 'email']))->assertOk()->assertSee('name="new_email"', false);

        $this->post('/member/config/email', ['reauth_grant' => $grant, 'new_email' => 'new@example.com'])
            ->assertRedirect(route('member.config', ['category' => 'email']));
        $this->assertSame(1, EmailChangeRequest::count());
        $this->get(route('member.config', ['category' => 'email']))->assertOk()->assertDontSee('name="new_email"', false);
    }

    public function test_a_wrong_password_returns_to_the_same_method_with_the_error(): void
    {
        $this->logInMember($this->withTotp(Member::factory()->create()));

        $this->from('/member/reauth/email-change?method=recovery')
            ->post('/member/reauth/email-change', ['method' => 'recovery', 'current_password' => 'wrong-password', 'recovery_code' => 'x'])
            ->assertRedirect('/member/reauth/email-change?method=recovery')
            ->assertSessionHasErrors('current_password');
    }

    public function test_a_wrong_password_keeps_what_the_check_is_for(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $this->logInMember($owner);
        $back = route('member.reauth.show', ['purpose' => 'ai-token', 'method' => 'password', 'subject' => $aiAccount->getKey()]);

        $this->from($back)
            ->post('/member/reauth/ai-token', ['method' => 'password', 'subject' => (string) $aiAccount->getKey(), 'current_password' => 'wrong-password'])
            ->assertRedirect($back)
            ->assertSessionHasErrors('current_password');
    }

    public function test_an_expired_grant_asks_again_without_the_address_typed(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        $grant = $this->grantFor($member, ReauthPurpose::EmailChange);
        $this->travel(ReauthPurpose::EmailChange->grantSeconds() + 1)->seconds();

        $this->post('/member/config/email', ['reauth_grant' => $grant, 'new_email' => 'typed@example.com'])
            ->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']));
        // Read off the store: the response's session assertions start it again, which drops the flash.
        $this->assertFalse(session()->has('_old_input'));

        $this->followingRedirects()->get(route('member.reauth.show', ['purpose' => 'email-change']))
            ->assertSee(__('Some time has passed, so please confirm it is you again.'))
            ->assertDontSee('typed@example.com');

        // Modern keeps the address in the page, never in the session.
        $this->from(route('member.config.email.edit'))->withHeader('X-Inertia', 'true')
            ->post('/member/config/email', ['reauth_grant' => $grant, 'new_email' => 'typed@example.com'])
            ->assertRedirect(route('member.config.email.edit'))
            ->assertSessionHasErrors('reauth')->assertSessionMissing('_old_input');
    }

    public function test_a_field_error_on_a_live_grant_keeps_the_address_typed(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        $grant = $this->grantFor($member, ReauthPurpose::EmailChange);

        $this->post('/member/config/email', ['reauth_grant' => $grant, 'new_email' => 'not-an-address'])
            ->assertSessionHasErrors('new_email')->assertSessionHasInput('new_email', 'not-an-address');
    }

    public function test_the_modern_page_carries_the_methods_the_dialog_offers(): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $this->logInMember($this->withPasskey($this->withTotp(Member::factory()->create())));

        $this->get(route('member.config.email.edit'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('member/config/email')
            ->where('reauth', ['password' => true, 'totp' => true, 'totpPaused' => false, 'passkey' => true, 'recoveryCodes' => true, 'external' => null]));
        $this->get('/member/reauth/email-change')->assertRedirect(route('member.config.email.edit'));
    }

    public function test_a_proof_from_the_old_path_does_not_save_the_email(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        PasskeyProof::issue($this->app['session.store'], $member, ReauthPurpose::EmailChange);

        $this->post('/member/config/email', ['current_password' => 'password', 'new_email' => 'new@example.com'])
            ->assertRedirect(route('member.reauth.show', ['purpose' => 'email-change']));

        $this->assertSame(0, EmailChangeRequest::count());
    }
}
