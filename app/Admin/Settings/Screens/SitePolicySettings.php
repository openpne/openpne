<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Support\Icons\Heroicon;

/** The terms of service and the privacy policy: Markdown that the public pages render as a member's body, never as operator HTML. */
final class SitePolicySettings extends SettingsScreen
{
    protected static int $navigationSort = 5;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedDocumentText;

    public static function getNavigationLabel(): string
    {
        return __('Site policy settings');
    }

    public static function groups(): array
    {
        return [SettingGroup::SitePolicy];
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::textarea(SnsSettingKey::UserAgreement, rows: 15),
                SettingField::textarea(SnsSettingKey::PrivacyPolicy, rows: 15),
            )->described(__('Markdown is available. Both pages are public — a signed-out visitor can read them.')),
        ];
    }
}
