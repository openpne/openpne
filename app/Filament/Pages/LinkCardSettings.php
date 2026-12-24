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
 * The link-preview switch decides whether the site makes outbound requests at all; the YouTube one
 * never makes the server request anything.
 */
class LinkCardSettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 19;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedLink;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Link preview settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Link preview settings');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::LinkCard;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection()];
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::LinkCardEnabled->value)
                    ->label(SnsSettingKey::LinkCardEnabled->label())
                    // The copy states the outbound fetch, even from restricted bodies, because "show
                    // previews" does not imply one; links to this site's own pages need no request.
                    ->helperText(__('This site will request the pages members link to, including from private posts and posts limited to %friends%. Those sites can tell the link was shared here. Links to pages on this site are never requested.')),
                Toggle::make(SnsSettingKey::YoutubeEmbedEnabled->value)
                    ->label(SnsSettingKey::YoutubeEmbedEnabled->label())
                    // Names what reaches YouTube and when, since "play" alone does not say whose browser asks.
                    ->helperText(__('A YouTube link in a post gets a frame with the video\'s picture that opens the player on the page. A reader\'s browser, signed in or not, loads the picture from YouTube (i.ytimg.com) when it shows the post, so YouTube receives their IP address; pressing the frame loads the player from youtube-nocookie.com, and YouTube also receives this site\'s address.')),
            ]);
    }
}
