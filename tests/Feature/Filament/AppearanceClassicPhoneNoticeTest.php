<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Admin\AdminApp;
use App\Admin\Items\Gadgets;
use App\Filament\Resources\BannerImages\BannerImageResource;
use App\Http\Middleware\SetLocale;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppearanceClassicPhoneNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE_CLAUSE = 'スマートフォンからの閲覧は常にモダン';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
        $this->withSession([SetLocale::ADMIN_SESSION_KEY => 'ja']);
    }

    /**
     * Read from the built navigation, so a screen added to the group later is covered without editing this list.
     *
     * @return list<string>
     */
    private function appearanceUrls(): array
    {
        app()->setLocale('ja');
        $group = collect(Filament::getCurrentPanel()->getNavigation())
            ->first(fn ($group) => $group->getLabel() === __('Appearance (Classic)'));
        $this->assertNotNull($group);

        $urls = collect($group->getItems())->map(fn (NavigationItem $item): string => (string) $item->getUrl())->values()->all();
        $this->assertGreaterThanOrEqual(7, count($urls));

        return $urls;
    }

    public function test_every_appearance_menu_screen_says_phones_get_modern_while_both_surfaces_are_served(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);

        foreach ($this->appearanceUrls() as $url) {
            $this->assertStringContainsString(self::PHONE_CLAUSE, $this->shown($url), $url);
        }
    }

    public function test_no_appearance_menu_screen_mentions_phones_under_classic_only(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);

        foreach ($this->appearanceUrls() as $url) {
            $shown = $this->shown($url);
            $this->assertStringNotContainsString('スマートフォン', $shown, $url);
            $this->assertStringNotContainsString('モダン', $shown, $url);
        }
    }

    public function test_the_gadget_list_points_at_the_modern_home_notice_and_login_message(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);

        $shown = $this->shown(Gadgets::getUrl());
        $this->assertStringContainsString('モダンのホームとログイン画面には、ガジェットとは別のお知らせとメッセージが出ます。', $shown);
        $this->assertStringNotContainsString('スマートフォンには届きません', $shown);
    }

    /** The page, or of a screen drawn in the browser what it is drawn from, whose text the page holds escaped. */
    private function shown(string $url): string
    {
        $response = $this->get($url)->assertOk();

        return AdminApp::serves($url)
            ? json_encode($response->viewData('page')['props'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : (string) $response->getContent();
    }

    public function test_the_banner_image_list_keeps_its_own_subheading_beside_the_notice(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);

        $this->get(BannerImageResource::getUrl('index'))
            ->assertOk()
            ->assertSee('各画像をどこに表示するかは「バナー」ページで選びます。バナーはクラシック画面にだけ表示され', false);

        config(['openpne.surface_mode' => 'classic_only']);

        $this->get(BannerImageResource::getUrl('index'))
            ->assertOk()
            ->assertSee('各画像をどこに表示するかは「バナー」ページで選びます。', false);
    }
}
