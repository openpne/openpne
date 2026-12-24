<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Support\Icons\Heroicon;

final class TimelineSettings extends SettingsScreen
{
    protected static int $navigationSort = 13;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedQueueList;

    public static function getNavigationLabel(): string
    {
        return __('%Activity% settings');
    }

    public static function group(): SettingGroup
    {
        return SettingGroup::Timeline;
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::toggle(SnsSettingKey::TimelineAllowWebPublic),
                SettingField::toggle(SnsSettingKey::TimelinePostingEnabled)
                    ->help(__('While off, members cannot post or reply; what is already posted stays.')),
                SettingField::toggle(SnsSettingKey::TimelineNewPostMailDefault)
                    ->help(__('A member who chose for themselves keeps their choice. The notification on the site is sent either way.')),
            ),
            SettingSection::of(
                SettingField::toggle(SnsSettingKey::DiaryAutoTimelinePost),
                SettingField::toggle(SnsSettingKey::GroupAutoTimelinePost),
            )->titled(
                __('Automatic posts'),
                __('Each new one becomes a line on the %activity%, posted as its author: a %diary% to its own audience (one open to the web goes to all members while the %activity% cannot be open to the web), a %topic% or event to every member when anyone may read its %community%, and not at all for a members-only %community%. Nothing is posted while the %activity% feature is off.'),
            ),
        ];
    }
}
