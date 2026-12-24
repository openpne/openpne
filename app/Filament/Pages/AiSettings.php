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
 * Whether members may create AI accounts, and how many each may own.
 *
 * Both settings are read at creation time only, which the page says out loud: switching the toggle
 * off closes the door without confiscating what is already behind it, so the accounts members
 * already own stay theirs to manage, empty and delete.
 */
class AiSettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 22;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedCpuChip;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('AI account settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('AI account settings');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::Ai;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection()];
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::AiAccountsEnabled->value)
                    ->label(SnsSettingKey::AiAccountsEnabled->label())
                    // Stated here because "allow" reads like a live permission: it is checked when an
                    // account is created and never again, so switching it off leaves the existing
                    // accounts running and their owners still able to empty and delete them.
                    ->helperText(__('Checked only when an account is created. Switching this off stops new ones; the accounts members already own keep working, and their owners can still manage and delete them.')),
                TextInput::make(SnsSettingKey::AiAccountLimit->value)
                    ->label(SnsSettingKey::AiAccountLimit->label())
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(100)
                    ->required(),
            ]);
    }
}
