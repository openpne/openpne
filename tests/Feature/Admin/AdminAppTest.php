<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\AdminApp;
use App\Auth\AdminEntry;
use App\Http\Middleware\LoadAdminRealmInFull;
use App\Http\Middleware\SetLocale;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** What stands between the admin app and everyone and everything outside it. */
class AdminAppTest extends TestCase
{
    use RefreshDatabase;

    private const VISIT = ['X-Inertia' => 'true', LoadAdminRealmInFull::ADMIN_APP => '1'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_a_guest_and_a_member_without_the_role_are_refused(): void
    {
        foreach (['/admin/timeline-settings', '/admin/diary-settings'] as $uri) {
            $this->get($uri)->assertRedirect(route('login'));
            $this->actingAs(Member::factory()->create(), 'member')->get($uri)->assertForbidden();
            $this->app['auth']->guard('member')->logout();
        }
    }

    public function test_the_role_without_the_second_proof_is_sent_to_the_entry(): void
    {
        $this->actingAs($this->createAdmin(), 'member');

        $this->get('/admin/timeline-settings?q=a')->assertRedirect(route('member.admin_entry'));
        $this->assertSame(url('/admin/timeline-settings?q=a'), session('url.intended'));
    }

    public function test_a_lapsed_proof_moves_the_window_on_a_visit_and_on_a_save_and_changes_nothing(): void
    {
        $this->actingAsAdmin()->get('/admin/diary-settings')->assertOk();
        session()->forget(AdminEntry::SESSION_KEY);

        $this->get('/admin/timeline-settings', self::VISIT)->assertStatus(409)->assertHeader('X-Inertia-Location', route('member.admin_entry'));
        $this->put('/admin/diary-settings', ['diary_search_enabled' => false], self::VISIT)
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('member.admin_entry'));
        $this->assertDatabaseMissing('sns_settings', ['key' => 'diary_search_enabled']);
    }

    public function test_no_screen_stays_in_the_browser_after_a_sign_out(): void
    {
        $this->actingAsAdmin();

        foreach (AdminApp::SCREENS as $screen) {
            foreach ([[], self::VISIT] as $headers) {
                $response = $this->get($screen::getUrl(), $headers);
                $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $screen);
            }
        }
    }

    /** TLS ends at a proxy that is not in TRUSTED_PROXIES: the request reads http, and OPENPNE_FORCE_HTTPS makes the links https. */
    public function test_it_answers_where_links_are_https_and_the_request_reads_http(): void
    {
        URL::forceScheme('https');
        $this->actingAsAdmin();

        $this->get('http://localhost/admin/members')->assertOk(); // the version is known from here on
        $this->get('http://localhost/admin/members', [...self::VISIT, 'X-Inertia-Version' => (string) Inertia::getVersion()])->assertOk();
        $this->put('http://localhost/admin/diary-settings', ['diary_search_enabled' => false], self::VISIT)
            ->assertStatus(303)
            ->assertRedirect('https://localhost/admin/diary-settings');
        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_search_enabled', 'value' => '0']);
    }

    public function test_a_visit_from_the_member_app_loads_the_page_in_full(): void
    {
        $this->actingAsAdmin()->get('/admin/timeline-settings', ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', url('/admin/timeline-settings'));
    }

    public function test_it_follows_the_panel_language_and_carries_nothing_of_the_member_pages(): void
    {
        $admin = Member::factory()->administrator()->create(['locale' => 'ja']);

        $this->actingAsAdmin($admin)->withSession([SetLocale::ADMIN_SESSION_KEY => 'en'])
            ->get('/admin/diary-settings')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('locale', 'en')
                ->where('title', 'Diary settings')
                ->has('navigation.0')
                ->missing('auth')
                ->missing('layoutHooks'));
    }

    public function test_a_classic_only_site_has_these_screens_as_well(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly->value);

        $this->actingAsAdmin()->get('/admin/diary-settings')->assertOk();
        $this->get('/admin/diary-settings', [...self::VISIT, 'X-Inertia-Version' => (string) Inertia::getVersion()])->assertOk()->assertHeader('X-Inertia');
    }

    /** Whichever way a package adds its rows, they stand in this sidebar as in the panel's. */
    public function test_the_sidebar_holds_a_package_s_rows(): void
    {
        $panel = Filament::getPanel('admin');
        $panel->navigationItems([
            NavigationItem::make('manual')->label(new HtmlString('The <b>manual</b> &amp; more'))->url('https://example.com/manual', shouldOpenInNewTab: true)->badge('42')->group('Package'),
            NavigationItem::make('heading')->label('Heading')->group('Package'),
            NavigationItem::make('under')->label('Under')->url('/admin/under')->group('Package')->parentItem('Heading'),
        ]);
        $panel->bootUsing(fn (Panel $panel) => $panel->navigationItems([NavigationItem::make('booted')->label('Booted')->url('/admin/booted')->group('Package')]));
        Filament::serving(fn () => Filament::registerNavigationItems([NavigationItem::make('served')->label('Served')->url('/admin/served')->group('Package')]));

        $rows = [];
        $this->actingAsAdmin()->get('/admin/diary-settings')->assertInertia(function (AssertableInertia $page) use (&$rows): void {
            $rows = collect($page->toArray()['props']['navigation'])->firstWhere('label', 'Package')['items'];
        });
        $rows = array_column($rows, null, 'label');

        $this->assertEqualsCanonicalizing(['The manual & more', 'Heading', 'Booted', 'Served'], array_keys($rows));
        $this->assertSame('42', $rows['The manual & more']['badge']);
        $this->assertTrue($rows['The manual & more']['newTab']);
        $this->assertFalse($rows['The manual & more']['inApp']);
        $this->assertNull($rows['Heading']['url']);
        $this->assertSame(['Under'], array_column($rows['Heading']['children'], 'label'));
    }
}
