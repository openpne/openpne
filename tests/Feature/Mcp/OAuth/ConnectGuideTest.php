<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\OAuth;

use App\Mcp\OAuth\ConnectGuide;
use App\Models\Member;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;

class ConnectGuideTest extends OAuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
    }

    public function test_a_member_with_nothing_connected_and_no_ai_accounts_on_offer_finds_how_to_connect(): void
    {
        $this->setSnsSetting(SnsSettingKey::SnsName, 'Harbour');
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get('/member/config')->assertInertia(fn ($page) => $page->where('form.connectAi', true)->missing('form.ai')->missing('form.connections'));
        $page = $this->get('/member/config/connections')->assertOk()->viewData('page')['props'];
        $this->assertSame(url('/mcp'), $page['address']);
        $this->assertStringContainsString(url('/mcp'), $page['brief']);
        $this->assertStringContainsString('"Harbour"', $page['brief']);
    }

    public function test_classic_offers_it_in_the_ai_category_without_the_boxes_of_ai_accounts(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get('/member/config')->assertSee('category=ai', false);
        // Another page that draws the same menu, with no category of its own.
        $this->get('/member/config?category=language')->assertSee('category=ai', false);
        $this->get('/member/config?category=ai')
            ->assertSee('member_config_connect_ai', false)
            ->assertSee(url('/mcp'))
            ->assertDontSee('member_config_ai"', false)
            ->assertDontSee('member_config_ai_disabled', false)
            ->assertDontSee('member_config_connections', false);
    }

    public function test_the_page_of_an_ai_account_leads_there_while_nothing_is_connected(): void
    {
        $owner = Member::factory()->create();
        $page = '/member/config/ai/'.Member::factory()->aiAccount($owner)->create()->getKey();
        $this->actingAs($owner, 'member');

        $this->get($page)->assertInertia(fn ($page) => $page->where('tokens.offersConnecting', true)->where('tokens.connections', 0));
        config(['openpne.surface_mode' => 'classic_only']);
        $this->get($page)->assertSee('member_ai_account_connection', false)->assertSee('No AI is connected yet');

        $this->setSnsSetting(Feature::Mcp->settingKey(), false);
        $this->get($page)->assertDontSee('member_ai_account_connection', false);
    }

    public function test_a_site_whose_mcp_server_is_off_offers_nothing(): void
    {
        $this->setSnsSetting(Feature::Mcp->settingKey(), false);
        $this->assertNothingOffered();
    }

    public function test_a_site_without_keys_offers_nothing(): void
    {
        // What routes/ai.php leaves out then, as OAuthKeysAbsentTest pins.
        $routes = new RouteCollection;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with((string) $route->getName(), 'passport.')) {
                $routes->add($route);
            }
        }
        Route::setRoutes($routes);

        $this->assertNothingOffered();
    }

    private function assertNothingOffered(): void
    {
        $member = Member::factory()->create();
        $this->assertFalse(ConnectGuide::offered());
        $this->actingAs($member, 'member')->get('/member/config')->assertInertia(fn ($page) => $page->where('form.connectAi', false));
        $this->get('/member/config/connections')->assertNotFound();

        config(['openpne.surface_mode' => 'classic_only']);
        $this->get('/member/config?category=ai')->assertDontSee('member_config_connect_ai', false)->assertDontSee('category=ai', false);
    }
}
