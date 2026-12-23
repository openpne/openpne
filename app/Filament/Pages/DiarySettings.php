<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\SettingGroupPage;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Edit the diary policy settings (whether members may make an entry web-public, and the site-wide search's switch and window).
 * `sns_settings` is authoritative; every field is stored verbatim on save and resolves to its
 * OpenPNE 3 default (web-public on) while no row exists.
 */
class DiarySettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 14;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedBookOpen;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('%Diary% settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('%Diary% settings');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::Diary;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection()];
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::DiaryAllowWebPublic->value)
                    ->label(SnsSettingKey::DiaryAllowWebPublic->label())
                    // The switch reaches further than its label: OpenPNE 3 made the whole module
                    // members-only while it was off, and OpenPNE 4 keeps that (EnsureWebPublicDiaryEnabled).
                    ->helperText(__('While off, guests cannot open any %diary% page at all.')),
                Toggle::make(SnsSettingKey::DiarySearchEnabled->value)
                    ->label(SnsSettingKey::DiarySearchEnabled->label())
                    ->helperText(__('The site-wide %diary% search. It does not affect the keyword filter inside a member\'s own archive.')),
                Toggle::make(SnsSettingKey::DiarySearchPeriodEnabled->value)
                    ->label(SnsSettingKey::DiarySearchPeriodEnabled->label()),
                TextInput::make(SnsSettingKey::DiarySearchPeriodDays->value)
                    ->label(SnsSettingKey::DiarySearchPeriodDays->label())
                    ->helperText(__('Counted back from today; 0 searches today only. Applies while the limit above is on.'))
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(SnsSettingKey::DIARY_SEARCH_PERIOD_MAX_DAYS)
                    ->required(),
                Toggle::make(SnsSettingKey::DiaryNewPostMailDefault->value)
                    ->label(SnsSettingKey::DiaryNewPostMailDefault->label())
                    ->helperText(__('A member who chose for themselves keeps their choice. The notification on the site is sent either way.')),
            ]);
    }
}
