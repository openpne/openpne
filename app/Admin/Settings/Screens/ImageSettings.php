<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Files\ImageUploadPolicy;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Filament\Support\Icons\Heroicon;

final class ImageSettings extends SettingsScreen
{
    protected static int $navigationSort = 20;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedPhoto;

    public static function getNavigationLabel(): string
    {
        return __('Image upload settings');
    }

    public static function group(): SettingGroup
    {
        return SettingGroup::Images;
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::toggle(SnsSettingKey::ImageUploadBrowserShrink)
                    ->help(__('A large picture (over :px px on a side, or over :kb KB) is written again on the member\'s device before it is sent, and its location data does not survive that. A picture that stays light, such as a screenshot, keeps its size; a photo is shrunk to :edge px. Off, the original file is sent and anything over the upload limit is refused, except a picture whose area the member chooses in a Modern picker (a profile image, %community% picture or header image).', [
                        'px' => number_format(ImageUploadPolicy::asPickedEdge()),
                        'edge' => number_format(ImageUploadPolicy::maxEdge()),
                        'kb' => number_format(intdiv(ImageUploadPolicy::passthroughBytes(), 1024)),
                    ])),
            ),
        ];
    }
}
