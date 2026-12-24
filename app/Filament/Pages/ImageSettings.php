<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\SettingGroupPage;
use App\Files\ImageUploadPolicy;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * @property-read Schema $form
 */
class ImageSettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 20;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedPhoto;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Image upload settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Image upload settings');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::Images;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection()];
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::ImageUploadBrowserShrink->value)
                    ->label(SnsSettingKey::ImageUploadBrowserShrink->label())
                    ->helperText(__('A large picture (over :px px on a side, or over :kb KB) is written again on the member\'s device before it is sent, and its location data does not survive that. A picture that stays light, such as a screenshot, keeps its size; a photo is shrunk to :edge px. Off, the original file is sent and anything over the upload limit is refused, except a picture whose area the member chooses in a Modern picker (a profile image, %community% picture or header image).', [
                        'px' => number_format(ImageUploadPolicy::asPickedEdge()),
                        'edge' => number_format(ImageUploadPolicy::maxEdge()),
                        'kb' => number_format(intdiv(ImageUploadPolicy::passthroughBytes(), 1024)),
                    ])),
            ]);
    }
}
