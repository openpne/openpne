<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Filament\Pages\DesignSettings;
use App\Support\OperatorContent;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use Filament\Support\Icons\Heroicon;

/** The operator HTML the Modern root view prints raw (docs/internals/security.md, "Administrator content"). */
final class HtmlInsertionSettings extends SettingsScreen
{
    protected static int $navigationSort = 9;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedCodeBracket;

    public static function getNavigationLabel(): string
    {
        return __('HTML insertion settings');
    }

    public static function canAccess(): bool
    {
        return OperatorContent::rawHtml() && SurfaceResolver::modernAvailable();
    }

    public static function groups(): array
    {
        return [SettingGroup::ModernInsert];
    }

    public function note(): string
    {
        return SurfaceResolver::coexists()
            ? __('Printed as written on every Modern screen outside the admin panel, which every phone visitor gets, the login screen included. A screen loads it once when opened and keeps it while the visitor moves on, so a script does not run again and a change shows only after a reload. The Classic screens take theirs from Custom CSS & HTML, which runs on every page.')
            : __('Printed as written on every screen outside the admin panel, the login screen included. A screen loads it once when opened and keeps it while the visitor moves on, so a script does not run again and a change shows only after a reload.');
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::textarea(SnsSettingKey::ModernHtmlHead, rows: 8),
                SettingField::textarea(SnsSettingKey::ModernHtmlBodyEnd, rows: 8),
            ),
        ];
    }

    public function links(): array
    {
        return [DesignSettings::class];
    }
}
