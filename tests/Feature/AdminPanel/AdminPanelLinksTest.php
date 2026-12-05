<?php

declare(strict_types=1);

namespace Tests\Feature\AdminPanel;

use App\Models\Member;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminPanelLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_modern_tells_an_administrator_about_their_own_panel_access(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);

        $this->actingAs(Member::factory()->administrator()->create(), 'member')->get('/member/config')
            ->assertInertia(fn (Assert $page) => $page->where('auth.user.canAccessAdmin', true));
    }

    public function test_modern_tells_a_member_nothing_about_an_administrator_they_view(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $admin = Member::factory()->administrator()->create();

        $response = $this->actingAs(Member::factory()->create(), 'member')->get("/member/{$admin->id}")
            ->assertInertia(fn (Assert $page) => $page->where('auth.user.canAccessAdmin', false));

        $this->assertStringNotContainsString('"canAccessAdmin":true', $response->getContent());
    }

    public function test_classic_pages_carry_the_panel_bar_for_an_administrator_only(): void
    {
        foreach (['/', '/member/config'] as $url) {
            $response = $this->actingAs(Member::factory()->administrator()->create(), 'member')->get($url)->assertOk();
            // Built after the request, which sets the locale the page renders in.
            $response->assertSee('<nav id="adminBar" aria-label="'.e(__('Admin panel')).'"><p><a href="'.e(url('/admin')).'">'.e(__('Admin panel')).'</a></p></nav>', false);

            $this->actingAs(Member::factory()->create(), 'member')->get($url)
                ->assertOk()
                ->assertDontSee('adminBar', false);
        }
    }

    public function test_the_panel_topbar_links_back_to_the_site(): void
    {
        Filament::setCurrentPanel('admin');

        $this->actingAsAdmin()->get('/admin')
            ->assertOk()
            ->assertSee('href="'.e(url('/')).'"', false)
            ->assertSee(__('Back to the site'));
    }
}
