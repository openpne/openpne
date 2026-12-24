<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Support\Icons\Heroicon;

final class DiarySettings extends SettingsScreen
{
    protected static int $navigationSort = 14;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedBookOpen;

    public static function getNavigationLabel(): string
    {
        return __('%Diary% settings');
    }

    public static function group(): SettingGroup
    {
        return SettingGroup::Diary;
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                // The switch reaches further than its label: EnsureWebPublicDiaryEnabled makes every diary page members-only.
                SettingField::toggle(SnsSettingKey::DiaryAllowWebPublic)
                    ->help(__('While off, guests cannot open any %diary% page at all.')),
                SettingField::toggle(SnsSettingKey::DiarySearchEnabled)
                    ->help(__('The site-wide %diary% search. It does not affect the keyword filter inside a member\'s own archive.')),
                SettingField::toggle(SnsSettingKey::DiarySearchPeriodEnabled),
                SettingField::number(SnsSettingKey::DiarySearchPeriodDays, 0, SnsSettingKey::DIARY_SEARCH_PERIOD_MAX_DAYS)
                    ->help(__('Counted back from today; 0 searches today only. Applies while the limit above is on.')),
                SettingField::toggle(SnsSettingKey::DiaryNewPostMailDefault)
                    ->help(__('A member who chose for themselves keeps their choice. The notification on the site is sent either way.')),
            ),
        ];
    }
}
