<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Features\Profile\ProfileVisibilityPolicy;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;

final class MemberPrivacySettings extends SettingsScreen
{
    protected static int $navigationSort = 2;

    public static function getNavigationGroup(): string
    {
        return __('Registration and members');
    }

    public static function getNavigationLabel(): string
    {
        return __('Member privacy settings');
    }

    public static function groups(): array
    {
        return [SettingGroup::Privacy];
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::toggle(SnsSettingKey::AllowWebPublicAge),
                SettingField::choice(SnsSettingKey::ProfileVisibilityPolicy, array_combine(
                    array_column(ProfileVisibilityPolicy::cases(), 'value'),
                    array_map(static fn (ProfileVisibilityPolicy $policy): array => ['label' => $policy->label()], ProfileVisibilityPolicy::cases()),
                ))
                    ->help(__('A member\'s own choice is kept while the site decides for everyone, and applies again once members may choose.')),
            ),
            SettingSection::of(
                SettingField::toggle(SnsSettingKey::AdministratorsEditMembers)
                    ->help(__('From the member list: the %nickname% and the profile items, but never the email address, the login ID or the password. The forms where members enter them say so, and a member is told in their notifications each time.')),
            ),
        ];
    }
}
