<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Admin\Settings\Screens\DiarySettings;
use App\Admin\Settings\Screens\GroupSettings;
use App\Admin\Settings\Screens\HtmlInsertionSettings;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Features\Auth\RegistrationMode;
use App\Filament\Pages\BrandingSettings;
use App\Filament\Pages\DesignSettings;
use App\Filament\Pages\InviteMembers;
use App\Filament\Pages\ThemeSettings;
use App\Filament\Resources\Diaries\Pages\ListDiaries;
use App\Filament\Resources\GroupCategories\GroupCategoryResource;
use App\Filament\Resources\Groups\Pages\ListGroups;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminScreenLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    /** @return array<string, array{SurfaceMode, RegistrationMode, bool}> */
    public static function sites(): array
    {
        $sites = [];
        foreach ([SurfaceMode::ClassicOnly, SurfaceMode::ModernOnly, SurfaceMode::ClassicDefault] as $surface) {
            foreach ([RegistrationMode::Invite, RegistrationMode::Closed] as $registration) {
                foreach ([false, true] as $raw) {
                    $sites["{$surface->value}, {$registration->value}".($raw ? ', raw' : '')] = [$surface, $registration, $raw];
                }
            }
        }

        return $sites;
    }

    #[DataProvider('sites')]
    public function test_each_screen_links_only_to_screens_that_open(SurfaceMode $surface, RegistrationMode $registration, bool $raw): void
    {
        config(['openpne.security.operator_raw_html' => $raw]);
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, $surface->value);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, $registration->value);

        $links = [
            InviteMembers::class => [RegistrationSettings::getUrl()],
            ListDiaries::class => [DiarySettings::getUrl()],
            ListGroups::class => [GroupSettings::getUrl(), GroupCategoryResource::getUrl('index')],
            BrandingSettings::class => [ThemeSettings::getUrl()],
            DesignSettings::class => [HtmlInsertionSettings::getUrl()],
        ];
        $opens = [
            InviteMembers::getUrl() => InviteMembers::canAccess(),
            ThemeSettings::getUrl() => ThemeSettings::canAccess(),
            DesignSettings::getUrl() => DesignSettings::canAccess(),
            HtmlInsertionSettings::getUrl() => HtmlInsertionSettings::canAccess(),
        ];

        foreach ($links as $screen => $targets) {
            if (! $screen::canAccess()) {
                continue;
            }

            $page = Livewire::test($screen);
            foreach ($targets as $url) {
                if ($opens[$url] ?? true) {
                    $page->assertSeeHtml('href="'.$url.'"');
                } else {
                    $page->assertDontSeeHtml('href="'.$url.'"');
                }
            }
        }
    }

    public function test_the_classic_only_logo_note_points_at_the_theme(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly->value);

        Livewire::test(BrandingSettings::class)
            ->assertSee(__('The header logo is set on the Theme page.'))
            ->assertSeeHtml('href="'.ThemeSettings::getUrl().'"');
    }

    /** Both surfaces: the link sits on the logo section, and the Classic-only note stays out. */
    public function test_the_theme_is_linked_once_while_the_logo_field_shows(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicDefault->value);

        $html = Livewire::test(BrandingSettings::class)->html();

        $this->assertSame(1, substr_count($html, 'href="'.ThemeSettings::getUrl().'"'));
    }
}
