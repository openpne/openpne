<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Admin\AdminApp;
use App\Admin\Settings\Screens\AiSettings;
use App\Admin\Settings\Screens\DiarySettings;
use App\Admin\Settings\Screens\FeatureSettings;
use App\Admin\Settings\Screens\GroupSettings;
use App\Admin\Settings\Screens\HtmlInsertionSettings;
use App\Admin\Settings\Screens\ImageSettings;
use App\Admin\Settings\Screens\LandingPageSettings;
use App\Admin\Settings\Screens\LinkCardSettings;
use App\Admin\Settings\Screens\LoginScreenSettings;
use App\Admin\Settings\Screens\MemberPrivacySettings;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Admin\Settings\Screens\SitePolicySettings;
use App\Admin\Settings\Screens\SnsBaseSettings;
use App\Admin\Settings\Screens\StickerSettings;
use App\Admin\Settings\Screens\TermSettings;
use App\Admin\Settings\Screens\TimelineSettings;
use App\Filament\Pages\BrandingSettings;
use App\Filament\Pages\MailTemplateSettings;
use App\Filament\Resources\GroupCategories\GroupCategoryResource;
use App\Filament\Resources\Profiles\ProfileResource;
use App\Filament\Resources\SiteReactions\SiteReactionResource;
use App\Filament\Resources\SiteStickers\SiteStickerResource;
use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sidebar conventions from docs/internals/admin-navigation.md: five groups, every entry placed
 * and sorted explicitly, no two entries reading alike. They bind App\Filament and App\Admin; a screen a package
 * adds to the panel is the package's to place.
 */
class AdminNavigationConventionsTest extends TestCase
{
    use RefreshDatabase;

    /** The groups AdminPanelProvider registers, by translation key. */
    private const GROUP_KEYS = ['Members', 'Content', 'Settings', 'Appearance (Classic)', 'System'];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    /**
     * Built from what the panel registers rather than from getNavigation(), which only returns what
     * the current request may see: InviteMembers hides itself on a closed registration mode and the
     * Classic appearance screens hide themselves on modern_only, so a canAccess()-derived set would
     * let those screens drift out of contract unchecked.
     *
     * @return list<class-string>
     */
    private function navigableScreens(): array
    {
        $panel = Filament::getCurrentPanel();

        $screens = array_filter(
            [...array_values($panel->getPages()), ...array_values($panel->getResources())],
            // Filament's own Dashboard sits above the groups by design.
            fn (string $screen): bool => str_starts_with($screen, 'App\\Filament\\')
                && $screen !== Dashboard::class
                && $screen::shouldRegisterNavigation(),
        );

        $this->assertNotEmpty($screens, 'The admin panel registers navigable screens to check.');

        return [...array_values($screens), ...AdminApp::SCREENS];
    }

    public function test_every_screen_sits_in_a_registered_group(): void
    {
        $groups = array_map(fn (string $key): string => __($key), self::GROUP_KEYS);

        foreach ($this->navigableScreens() as $screen) {
            $this->assertContains(
                $screen::getNavigationGroup(),
                $groups,
                "{$screen} must sit in one of the registered navigation groups.",
            );
        }
    }

    public function test_every_group_holds_a_screen(): void
    {
        $held = array_map(fn (string $screen): ?string => $screen::getNavigationGroup(), $this->navigableScreens());

        foreach (self::GROUP_KEYS as $key) {
            $this->assertContains(__($key), $held, "The {$key} group lost its last screen; drop the group or give it one.");
        }
    }

    public function test_every_screen_declares_its_sort(): void
    {
        foreach ($this->navigableScreens() as $screen) {
            $this->assertNotNull(
                $screen::getNavigationSort(),
                "{$screen} must declare \$navigationSort — an unsorted entry falls to discovery order.",
            );
        }
    }

    public function test_sort_is_unique_within_a_group(): void
    {
        $taken = [];

        foreach ($this->navigableScreens() as $screen) {
            $group = (string) $screen::getNavigationGroup();
            $sort = $screen::getNavigationSort();

            $this->assertArrayNotHasKey(
                $sort,
                $taken[$group] ?? [],
                "{$screen} takes sort {$sort} in \"{$group}\", already held by ".($taken[$group][$sort] ?? '').'.',
            );

            $taken[$group][$sort] = $screen;
        }
    }

    /**
     * Compared on the rendered label, not the key: %term% substitution and the two locales both
     * collapse distinct keys onto one string, and it is the rendered string an operator scans.
     */
    public function test_labels_are_unique_in_every_locale(): void
    {
        foreach (['en', 'ja'] as $locale) {
            app()->setLocale($locale);

            $seen = [];

            foreach ($this->navigableScreens() as $screen) {
                $label = $screen::getNavigationLabel();

                $this->assertStringNotContainsString(
                    '%',
                    $label,
                    "{$screen} renders the {$locale} label \"{$label}\": a placeholder that is not a registered term survives rendering.",
                );

                $this->assertArrayNotHasKey(
                    $label,
                    $seen,
                    "{$screen} renders the {$locale} label \"{$label}\", already used by ".($seen[$label] ?? '').'.',
                );

                $seen[$label] = $screen;
            }
        }
    }

    public function test_settings_group_labels_name_their_subject(): void
    {
        foreach (['en' => ' settings', 'ja' => '設定'] as $locale => $suffix) {
            app()->setLocale($locale);

            $settings = __('Settings');

            foreach ($this->navigableScreens() as $screen) {
                if ($screen::getNavigationGroup() !== $settings) {
                    continue;
                }

                $this->assertStringEndsWith(
                    $suffix,
                    $screen::getNavigationLabel(),
                    "{$screen} must be labelled \"<Subject> settings\".",
                );
            }
        }
    }

    /** A new settings screen fails here until it is given its place in this list (docs/internals/admin-navigation.md, "Settings order"). */
    public function test_settings_group_keeps_its_order(): void
    {
        $settings = __('Settings');

        $screens = array_values(array_filter(
            $this->navigableScreens(),
            fn (string $screen): bool => $screen::getNavigationGroup() === $settings,
        ));
        usort($screens, fn (string $a, string $b): int => $a::getNavigationSort() <=> $b::getNavigationSort());

        $this->assertSame([
            SnsBaseSettings::class,
            RegistrationSettings::class,
            MemberPrivacySettings::class,
            ProfileResource::class,
            SitePolicySettings::class,
            MailTemplateSettings::class,
            TermSettings::class,
            BrandingSettings::class,
            HtmlInsertionSettings::class,
            LoginScreenSettings::class,
            LandingPageSettings::class,
            FeatureSettings::class,
            TimelineSettings::class,
            DiarySettings::class,
            GroupSettings::class,
            GroupCategoryResource::class,
            SiteReactionResource::class,
            StickerSettings::class,
            SiteStickerResource::class,
            ImageSettings::class,
            LinkCardSettings::class,
            AiSettings::class,
        ], $screens);
    }
}
