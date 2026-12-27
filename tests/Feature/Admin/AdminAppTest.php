<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\AdminApp;
use App\Admin\AdminRows;
use App\Admin\Dashboard\Dashboard;
use App\Auth\AdminEntry;
use App\Features\Auth\RegistrationMode;
use App\Http\Middleware\LoadAdminRealmInFull;
use App\Http\Middleware\SetLocale;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use ErrorException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\HtmlString;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use TypeError;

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

        // The page loaded in full is asked where every screen is opened, below.
        foreach (AdminApp::SCREENS as $screen) {
            $response = $this->get($screen::getUrl(), self::VISIT);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $screen);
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

    /** Every address the sidebar and the screens link to, on each kind of site, opens; one that does not open is on neither. */
    #[DataProvider('sites')]
    public function test_every_screen_opens_or_is_refused_and_linked_nowhere(SurfaceMode $surface, RegistrationMode $registration, bool $raw): void
    {
        config(['openpne.security.operator_raw_html' => $raw]);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, $surface->value);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, $registration->value);
        $this->actingAsAdmin();

        $linked = [];
        foreach (AdminApp::SCREENS as $screen) {
            $response = $this->get($screen::getUrl());
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $screen);
            if ($screen::canAccess()) {
                $props = $response->assertOk()->inertiaProps();
                $linked = [...$linked, ...array_column($props['links'] ?? [], 'url')];
            } else {
                $this->assertContains($response->getStatusCode(), [403, 404], $screen);
            }
        }

        $open = array_map(fn (string $screen): string => $screen::getUrl(), array_filter(AdminApp::SCREENS, fn (string $screen): bool => $screen::canAccess()));
        $this->assertSame([], array_values(array_diff($linked, $open)));
        $listed = array_merge(...array_column(AdminApp::navigation(), 'items'));
        $this->assertSame(url('/'), $listed[0]['url']);
        $this->assertSame(url('/admin'), $listed[1]['url']);
        sort($open);
        $rows = array_column(array_slice($listed, 1), 'url');
        sort($rows);
        $this->assertSame($open, $rows);
    }

    /** @return array<string, array{SurfaceMode, RegistrationMode, bool}> */
    public static function sites(): array
    {
        return [
            'Classic only' => [SurfaceMode::ClassicOnly, RegistrationMode::Invite, false],
            'Modern only, closed' => [SurfaceMode::ModernOnly, RegistrationMode::Closed, false],
            'both, raw' => [SurfaceMode::ClassicDefault, RegistrationMode::Open, true],
        ];
    }

    public function test_the_sidebar_holds_a_package_s_rows(): void
    {
        $rows = app(AdminRows::class);
        $rows->add(fn (): array => ['group' => __('System'), 'label' => 'Report', 'url' => url('/admin/report')]);
        $rows->add(fn (): array => ['group' => 'Package', 'label' => 'Manual', 'url' => 'https://example.com/manual']);
        $rows->add(fn (): ?array => null);
        $rows->add(fn (): array => throw new RuntimeException('broken'));
        $rows->add(fn (): array => ['group' => 'Package', 'label' => ['en' => 'List'], 'url' => 'https://example.com/list']);
        $rows->add(fn (): array => ['group' => 'Package', 'label' => new HtmlString('<b>Terms</b> &amp; more'), 'url' => 'https://example.com/terms']);
        Exceptions::fake();

        $groups = $this->actingAsAdmin()->get('/admin/diary-settings')->assertOk()->inertiaProps('navigation');

        $this->assertSame([null, null, ...array_map(__(...), AdminApp::GROUPS), 'Package'], array_column($groups, 'label'));
        $this->assertSame(['label' => 'Report', 'url' => url('/admin/report'), 'inApp' => false], array_last(array_column($groups, null, 'label')[__('System')]['items']));
        $this->assertSame([
            ['label' => 'Manual', 'url' => 'https://example.com/manual', 'inApp' => false],
            ['label' => 'Terms & more', 'url' => 'https://example.com/terms', 'inApp' => false],
        ], array_last($groups)['items']);
        Exceptions::assertReported(RuntimeException::class);
        Exceptions::assertReported(TypeError::class);
    }

    public function test_a_package_places_its_rows_and_counts_what_waits(): void
    {
        $rows = app(AdminRows::class);
        $row = fn (?string $group, string $label, array $more = []): array => ['group' => $group, 'label' => $label, 'url' => url('/admin/'.$label), ...$more];
        $rows->add(fn (): array => $row('Last', 'last'));
        $rows->add(fn (): array => $row('News', 'plain', ['badge' => 0]));
        $rows->add(fn (): array => $row('News', 'unread', ['badge' => 3, 'ahead' => true]));
        $rows->add(fn (): array => $row(null, 'alone', ['badge' => 1]));
        $rows->add(fn (): array => $row(__('System'), 'system', ['ahead' => true]));
        $rows->add(fn (): array => $row('Last', 'cached', ['badge' => '2']));
        $rows->add(fn (): array => ['label' => 'nowhere', 'url' => url('/admin/nowhere')]);
        Exceptions::fake();

        $groups = $this->actingAsAdmin()->get('/admin')->assertOk()->inertiaProps('navigation');

        $this->assertSame([null, null, 'News', ...array_map(__(...), AdminApp::GROUPS), 'Last'], array_column($groups, 'label'));
        $this->assertSame([
            AdminApp::link(Dashboard::class),
            ['label' => 'alone', 'url' => url('/admin/alone'), 'inApp' => false, 'badge' => 1],
        ], $groups[1]['items']);
        $this->assertSame([
            ['label' => 'plain', 'url' => url('/admin/plain'), 'inApp' => false],
            ['label' => 'unread', 'url' => url('/admin/unread'), 'inApp' => false, 'badge' => 3],
        ], $groups[2]['items']);
        $this->assertSame(['label' => 'cached', 'url' => url('/admin/cached'), 'inApp' => false, 'badge' => 2], array_last($groups)['items'][1]);
        Exceptions::assertReported(ErrorException::class);
        Exceptions::assertReportedCount(1);
    }

    public function test_the_page_is_titled_with_the_site_and_the_panel(): void
    {
        $page = $this->actingAsAdmin()->get('/admin/members');

        $page->assertSee('<title inertia>'.e(sns_name().' '.__('Admin panel')).'</title>', false);
    }
}
