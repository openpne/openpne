<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\AuthenticateMember;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_screen_renders_the_classic_surface_by_default(): void
    {
        // surface_mode is classic_default in the test env, so a guest gets the OpenPNE 3 Blade shell
        // with the page_member_login body id and the pre-login insecure_page class.
        $response = $this->get('/login');

        $response->assertStatus(200);
        $response->assertSee('id="page_member_login"', false);
        $response->assertSee('insecure_page', false);
        $response->assertSee('name="email"', false);
    }

    public function test_login_screen_renders_the_modern_surface_when_selected(): void
    {
        config()->set('openpne.surface_mode', 'modern_default');

        $this->get('/login')
            ->assertStatus(200)
            ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/login'));
    }

    public function test_openpne3_login_url_redirects_to_the_canonical_login(): void
    {
        // OpenPNE 3 served login at /member/login/*; the legacy URL stays reachable.
        $this->get('/member/login')->assertRedirect('/login');
        $this->get('/member/login/foo/bar')->assertRedirect('/login');
    }

    public function test_members_can_authenticate_with_valid_credentials(): void
    {
        $member = Member::factory()->create();

        $response = $this->post('/login', [
            'email' => $member->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($member);
        $this->assertSessionBindsPassword($member);
        $response->assertRedirect('/'); // surface-aware root landing
    }

    /** Spellings that the identifier collation of MySQL and MariaDB takes for hanako@example.com. */
    public static function spellings(): array
    {
        return [
            'capitals' => ['HANAKO@Example.com'],
            'an invisible character at the end' => ["hanako@example.com\u{FE0F}"],
            'many invisible characters' => ['hanako@example.com'.str_repeat("\u{FE0F}", 500)],
            'an invisible character inside' => ["han\u{34F}ako@example.com"],
            'a control character' => ["han\x01ako@example.com"],
            'full-width letters' => ['hanako@ｅｘａｍｐｌｅ.com'],
        ];
    }

    #[DataProvider('spellings')]
    public function test_every_spelling_of_an_address_spends_the_same_login_limit(string $typed): void
    {
        app(SnsSettingService::class)->put(SnsSettingKey::CaptchaEnabled, false);
        Member::factory()->create(['email' => 'hanako@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'hanako@example.com', 'password' => 'wrong'])->assertRedirect();
        }

        // SQLite finds no row for some of them, so there a fresh limit gives nothing away.
        $response = $this->post('/login', ['email' => $typed, 'password' => 'password']);
        if (DB::getDriverName() !== 'sqlite') {
            $response->assertStatus(429);
        }
        $this->assertFalse(auth()->guard('member')->check());
        $this->post('/login', ['email' => 'taro@example.com', 'password' => 'wrong'])->assertRedirect();
    }

    public function test_addresses_too_long_to_weigh_share_one_login_limit(): void
    {
        app(SnsSettingService::class)->put(SnsSettingKey::CaptchaEnabled, false);

        for ($i = 0; $i < 6; $i++) {
            $this->post('/login', ['email' => 'hanako@example.com'.str_repeat("\u{FE0F}", 1000 + $i), 'password' => 'wrong'])
                ->assertStatus($i < 5 ? 302 : 429);
        }
    }

    public function test_the_login_limit_does_not_tell_whether_an_address_has_an_account(): void
    {
        app(SnsSettingService::class)->put(SnsSettingKey::CaptchaEnabled, false);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'wrong'])->assertRedirect();
        }

        $this->post('/login', ['email' => "nobody@example.com\u{FE0F}", 'password' => 'wrong'])
            ->assertStatus(DB::getDriverName() === 'sqlite' ? 302 : 429);
    }

    /** What a browser sends for a stored address in full-width letters. */
    public function test_an_upgraded_address_in_full_width_letters_signs_in_as_a_browser_sends_it(): void
    {
        $member = Member::factory()->create();
        DB::table('members')->where('id', $member->id)->update(['email' => 'hanako@ｅｘａｍｐｌｅ.com']);

        $this->post('/login', ['email' => 'hanako@example.com', 'password' => 'password']);

        $this->assertSame(DB::getDriverName() !== 'sqlite', auth()->guard('member')->check());
    }

    public function test_the_classic_login_form_offers_no_remember_me_checkbox(): void
    {
        $this->get('/login')
            ->assertStatus(200)
            ->assertSee('name="password"', false)
            ->assertDontSee('name="remember"', false);
    }

    public function test_a_login_issues_no_recaller_cookie_even_when_asked(): void
    {
        $member = Member::factory()->create();

        $response = $this->post('/login', [
            'email' => $member->email,
            'password' => 'password',
            'remember' => '1',
        ]);

        $this->assertAuthenticatedAs($member);
        $response->assertCookieMissing(auth()->guard()->getRecallerName());
        $this->assertNull($member->fresh()->remember_token);
    }

    public function test_a_successful_login_verifies_credentials_exactly_once(): void
    {
        // With the two-factor feature on, Fortify's login pipeline calls the authentication
        // callback twice per successful login; the callback memoises the resolved member so the
        // second call must not re-run the bcrypt verification (FortifyServiceProvider).
        $counting = new class extends AuthenticateMember
        {
            public int $calls = 0;

            public function __invoke(Request $request): ?Member
            {
                $this->calls++;

                return parent::__invoke($request);
            }
        };
        $this->app->instance(AuthenticateMember::class, $counting);
        $member = Member::factory()->create();

        $this->post('/login', ['email' => $member->email, 'password' => 'password']);

        $this->assertAuthenticatedAs($member);
        $this->assertSame(1, $counting->calls);
    }

    public function test_authenticated_members_visiting_login_are_redirected_through_the_root(): void
    {
        // Not straight to /dashboard (the framework default), so the landing stays surface-aware.
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/login')->assertRedirect('/');
    }

    public function test_members_cannot_authenticate_with_invalid_password(): void
    {
        $member = Member::factory()->create();

        $this->post('/login', [
            'email' => $member->email,
            'password' => 'wrong-password',
        ]);

        $this->assertGuest();
    }

    public function test_a_rejected_member_cannot_authenticate_even_with_the_right_password(): void
    {
        // is_login_rejected is OpenPNE 3's admin ban (carried by the upgrade); a banned member
        // must not log in even with valid credentials.
        $member = Member::factory()->create();
        $member->forceFill(['is_login_rejected' => true])->save();

        $this->post('/login', [
            'email' => $member->email,
            'password' => 'password',
        ]);

        $this->assertGuest();
    }

    public function test_members_can_logout(): void
    {
        $member = Member::factory()->create();

        $response = $this->actingAs($member)->post('/logout');

        $this->assertGuest();
        $response->assertRedirect('/');
    }

    public function test_guests_are_redirected_from_dashboard_to_login(): void
    {
        $response = $this->get('/dashboard');

        $response->assertRedirect('/login');
    }

    public function test_authenticated_members_can_access_dashboard(): void
    {
        $member = Member::factory()->create();

        $response = $this->actingAs($member)->get('/dashboard');

        $response->assertStatus(200);
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('dashboard')
            ->where('auth.user.id', $member->id)
            ->where('auth.user.name', $member->name)
            ->where('auth.user.email', $member->email)
        );
    }

    public function test_root_redirects_to_login_for_guests(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_root_renders_the_classic_home_for_authenticated_members_by_default(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertSee('id="page_member_home"', false);
    }
}
