<?php

declare(strict_types=1);

namespace Tests\Feature\AdminPanel;

use App\Models\Member;
use Dom\Element;
use Dom\HTMLDocument;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\InstallsPanelExtension;
use Tests\TestCase;

class AdminPanelLinksTest extends TestCase
{
    use InstallsPanelExtension;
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

    public function test_classic_settings_list_the_panel_for_an_administrator_only(): void
    {
        $this->actingAs(Member::factory()->administrator()->create(), 'member')->get('/member/config')
            ->assertOk()
            ->assertSee('<li id="pageNav_admin"><a href="'.e(url('/admin')).'">'.e(__('Admin panel')).'</a></li>', false);

        $this->actingAs(Member::factory()->create(), 'member')->get('/member/config')
            ->assertOk()
            ->assertDontSee('pageNav_admin', false);
    }

    public function test_the_panel_sidebar_opens_with_the_way_back_to_the_site_in_a_group_of_its_own(): void
    {
        Filament::setCurrentPanel('admin');

        $html = $this->actingAsAdmin()->get('/admin/add-on-page')->assertOk()->getContent();
        $groups = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.fi-sidebar-nav-groups > .fi-sidebar-group');
        $links = fn (int $i): array => array_map(
            fn (Element $a): array => [$a->getAttribute('href'), trim($a->textContent)],
            iterator_to_array($groups->item($i)->querySelectorAll('a.fi-sidebar-item-btn')),
        );

        $this->assertSame([[url('/'), __('Back to the site')]], $links(0));
        $this->assertSame(url('/admin'), $links(1)[0][0]);
    }
}
