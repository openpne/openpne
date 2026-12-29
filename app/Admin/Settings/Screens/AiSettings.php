<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\AiProposals\ProposalsScreen;
use App\Admin\Members\MemberListScreen;
use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;

final class AiSettings extends SettingsScreen
{
    protected static int $navigationSort = 11;

    public static function getNavigationGroup(): string
    {
        return __('Features');
    }

    public static function getNavigationLabel(): string
    {
        return __('AI account settings');
    }

    public static function groups(): array
    {
        return [SettingGroup::Ai];
    }

    public function note(): string
    {
        return __('An AI account takes part under a name of its own, marked AI. The member who made it connects the AI they use to it. Members can also connect their AI to act under their own name, with no AI account; the MCP server in the feature settings switches both.');
    }

    public function links(): array
    {
        return [MemberListScreen::class, ProposalsScreen::class];
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                // "Allow" reads like a live permission, so the help says when it is asked.
                SettingField::toggle(SnsSettingKey::AiAccountsEnabled)
                    ->help(__('Checked only when an account is created. Switching this off stops new ones; the accounts members already own keep working, and their owners can still manage and delete them.')),
                SettingField::number(SnsSettingKey::AiAccountLimit, 0, 100),
            )->described(__('An AI account can help run the site too: find bad posts or look over the settings, and propose what to do. Nothing happens until an administrator approves. Let one do so in the member list, from its menu.')),
        ];
    }
}
