<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\SettingGroupPage;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Edit the timeline policy settings (whether members may make a post web-public, whether they may post
 * at all, and which records the site announces on the timeline).
 * `sns_settings` is authoritative; every field is stored verbatim on save and resolves to its
 * fail-closed default (web-public off) while no row exists.
 */
class TimelineSettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 13;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedQueueList;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('%Activity% settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('%Activity% settings');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::Timeline;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection(), $this->buildAnnouncementSection()];
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::TimelineAllowWebPublic->value)
                    ->label(SnsSettingKey::TimelineAllowWebPublic->label()),
                Toggle::make(SnsSettingKey::TimelinePostingEnabled->value)
                    ->label(SnsSettingKey::TimelinePostingEnabled->label())
                    ->helperText(__('While off, members cannot post or reply; what is already posted stays.')),
                Toggle::make(SnsSettingKey::TimelineNewPostMailDefault->value)
                    ->label(SnsSettingKey::TimelineNewPostMailDefault->label())
                    ->helperText(__('A member who chose for themselves keeps their choice. The notification on the site is sent either way.')),
            ]);
    }

    private function buildAnnouncementSection(): Section
    {
        $announce = static fn (SnsSettingKey $key): Toggle => Toggle::make($key->value)
            ->label($key->label());

        return Section::make(__('Automatic posts'))
            ->description(__('Each new one becomes a line on the %activity%, posted as its author: a %diary% to its own audience (one open to the web goes to all members while the %activity% cannot be open to the web), a %topic% or event to every member when anyone may read its %community%, and not at all for a members-only %community%. Nothing is posted while the %activity% feature is off.'))
            ->schema([$announce(SnsSettingKey::DiaryAutoTimelinePost), $announce(SnsSettingKey::GroupAutoTimelinePost)]);
    }
}
