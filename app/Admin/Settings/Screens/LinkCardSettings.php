<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Support\Icons\Heroicon;

/** The link-preview switch decides whether the site makes outbound requests at all; the YouTube one never makes the server request anything. */
final class LinkCardSettings extends SettingsScreen
{
    protected static int $navigationSort = 21;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedLink;

    public static function getNavigationLabel(): string
    {
        return __('Link preview settings');
    }

    public static function group(): SettingGroup
    {
        return SettingGroup::LinkCard;
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                // The help states the outbound fetch, even from restricted bodies, because "show previews" does not imply one.
                SettingField::toggle(SnsSettingKey::LinkCardEnabled)
                    ->help(__('This site will request the pages members link to, including from private posts and posts limited to %friends%. Those sites can tell the link was shared here. Links to pages on this site are never requested.')),
                // Names what reaches YouTube and when, since "play" alone does not say whose browser asks.
                SettingField::toggle(SnsSettingKey::YoutubeEmbedEnabled)
                    ->help(__('A YouTube link in a post gets a frame with the video\'s picture that opens the player on the page. A reader\'s browser, signed in or not, loads the picture from YouTube (i.ytimg.com) when it shows the post, so YouTube receives their IP address; pressing the frame loads the player from youtube-nocookie.com, and YouTube also receives this site\'s address.')),
            ),
        ];
    }
}
