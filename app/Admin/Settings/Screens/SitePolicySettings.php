<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;

/** The terms of service and the privacy policy: drawn on public pages, Classic's among them, where a script in HTML runs (App\Support\OperatorText). */
final class SitePolicySettings extends SettingsScreen
{
    protected static int $navigationSort = 3;

    public static function getNavigationGroup(): string
    {
        return __('Whole site');
    }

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
                SettingField::operatorText(SnsSettingKey::UserAgreement, rows: 15),
                SettingField::operatorText(SnsSettingKey::PrivacyPolicy, rows: 15),
            )->described(__('Both pages are public — a signed-out visitor can read them.')),
        ];
    }
}
