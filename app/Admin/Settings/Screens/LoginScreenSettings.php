<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Filament\Support\Icons\Heroicon;

/** What the Modern login screen says above its form: Markdown rendered as a member's body, never as operator HTML. */
final class LoginScreenSettings extends SettingsScreen
{
    protected static int $navigationSort = 10;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedArrowRightEndOnRectangle;

    public static function getNavigationLabel(): string
    {
        return __('Login page settings');
    }

    public static function canAccess(): bool
    {
        return SurfaceResolver::modernAvailable();
    }

    public static function groups(): array
    {
        return [SettingGroup::LoginScreen];
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::textarea(SnsSettingKey::LoginMessage, rows: 10)
                    // A modern_only site never sees Classic, so nothing there may name a surface (docs/internals/classic-compatibility.md).
                    ->help(SurfaceResolver::classicAvailable()
                        ? __('Markdown is available. It is shown above the form on the Modern login screen, which every phone visitor gets; the Classic login screen is edited under Appearance (Classic) > Gadgets.')
                        : __('Markdown is available. It is shown above the form on the login screen.')),
            ),
        ];
    }

    public function links(): array
    {
        return [LandingPageSettings::class];
    }
}
