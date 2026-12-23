<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\Profile\ProfileVisibilityPolicy;
use App\Filament\Support\SettingGroupPage;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Edit the member-privacy policy settings (whether members may make their age visible to web guests,
 * and who may see a profile page). `sns_settings` is authoritative; every field is stored verbatim
 * on save and resolves to its fail-closed default (age not web-public, pages members-only) while no row exists.
 */
class MemberPrivacySettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 3;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedEye;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Member privacy settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Member privacy settings');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::Privacy;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection()];
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::AllowWebPublicAge->value)
                    ->label(SnsSettingKey::AllowWebPublicAge->label()),
                Radio::make(SnsSettingKey::ProfileVisibilityPolicy->value)
                    ->label(SnsSettingKey::ProfileVisibilityPolicy->label())
                    ->options(array_combine(
                        array_column(ProfileVisibilityPolicy::cases(), 'value'),
                        array_map(static fn (ProfileVisibilityPolicy $policy): string => $policy->label(), ProfileVisibilityPolicy::cases()),
                    ))
                    ->helperText(__('A member\'s own choice is kept while the site decides for everyone, and applies again once members may choose.'))
                    ->required(),
            ]);
    }
}
