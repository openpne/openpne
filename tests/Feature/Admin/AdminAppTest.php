<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Auth\AdminEntry;
use App\Http\Middleware\LoadAdminRealmInFull;
use App\Http\Middleware\SetLocale;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
