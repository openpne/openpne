<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteStickers\Schemas;

use App\Features\Stickers\PictureSticker;
use App\Files\SniffedType;
use App\Files\UploadLimit;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class SiteStickerForm
{
    public static function configure(Schema $schema): Schema
    {
        $maxDimension = UploadLimit::dimension();

        return $schema
            ->columns(1)
            ->components([
                FileUpload::make('image')
                    ->label(__('Image'))
                    ->image()
                    ->acceptedFileTypes(SniffedType::withRawNames(['image/jpeg', 'image/png', 'image/gif', 'image/webp']))
                    ->maxSize(UploadLimit::kilobytes())
                    ->rules(["dimensions:max_width={$maxDimension},max_height={$maxDimension}"])
                    ->storeFiles(false)
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->helperText(fn (string $operation): string => $operation === 'edit'
                        ? __('Upload a new image to replace the current one. Messages already sent show the new one too.')
                        : __('A square of about 640 pixels with a clear background works best.')),

                TextInput::make('name')
                    ->label(__('Name'))
                    ->helperText(__('Shown in notifications, search results and wherever the picture cannot be shown.'))
                    ->required()
                    ->maxLength(PictureSticker::MAX_NAME)
                    ->trim(),

                Toggle::make('is_enabled')
                    ->label(__('Members can choose it'))
                    ->default(true),
            ]);
    }
}
