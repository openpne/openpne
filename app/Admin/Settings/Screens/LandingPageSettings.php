<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\ModernGroupList;
use App\Support\ModernHome;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Filament\Support\Icons\Heroicon;

final class LandingPageSettings extends SettingsScreen
{
    protected static int $navigationSort = 11;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedViewColumns;

    public static function getNavigationLabel(): string
    {
        return __('Home & notice settings');
    }

    public static function canAccess(): bool
    {
        return SurfaceResolver::modernAvailable();
    }

    public static function groups(): array
    {
        return [SettingGroup::LandingPage];
    }

    public function note(): string
    {
        return SurfaceResolver::classicAvailable()
            ? __('What the Modern screens open as home and from the %community% list, and the notice at the top of the Modern home.')
            : __('What opens as home and from the %community% list, and the notice at the top of the home.');
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::choice(SnsSettingKey::ModernHome, self::options(ModernHome::cases()))
                    ->help(__('The other page stays in the menu.')),
                SettingField::choice(SnsSettingKey::ModernGroupList, self::options(ModernGroupList::cases())),
            ),
            SettingSection::of(
                SettingField::textarea(SnsSettingKey::HomeNotice, rows: 10)
                    ->help(SurfaceResolver::classicAvailable()
                        ? __('Markdown is available. It is shown at the top of the Modern home, which every phone visitor gets; the Classic home has its own, the Information Box gadget under Appearance (Classic) > Gadgets.')
                        : __('Markdown is available. It is shown at the top of the home.')),
            ),
        ];
    }

    public function links(): array
    {
        return [LoginScreenSettings::class];
    }

    /**
     * @param  list<ModernHome>|list<ModernGroupList>  $cases
     * @return array<string, array{label: string, description: string}>
     */
    private static function options(array $cases): array
    {
        $options = [];
        foreach ($cases as $case) {
            $options[$case->value] = ['label' => __($case->label()), 'description' => __($case->description())];
        }

        return $options;
    }
}
