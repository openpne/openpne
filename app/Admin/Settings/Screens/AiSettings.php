<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Support\Icons\Heroicon;

final class AiSettings extends SettingsScreen
{
    protected static int $navigationSort = 22;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedCpuChip;

    public static function getNavigationLabel(): string
    {
        return __('AI account settings');
    }

    public static function group(): SettingGroup
    {
        return SettingGroup::Ai;
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                // "Allow" reads like a live permission, so the help says when it is asked.
                SettingField::toggle(SnsSettingKey::AiAccountsEnabled)
                    ->help(__('Checked only when an account is created. Switching this off stops new ones; the accounts members already own keep working, and their owners can still manage and delete them.')),
                SettingField::number(SnsSettingKey::AiAccountLimit, 0, 100),
            ),
        ];
    }
}
