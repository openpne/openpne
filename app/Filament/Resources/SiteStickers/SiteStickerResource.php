<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteStickers;

use App\Filament\Resources\SiteStickers\Pages\CreateSiteSticker;
use App\Filament\Resources\SiteStickers\Pages\EditSiteSticker;
use App\Filament\Resources\SiteStickers\Pages\ListSiteStickers;
use App\Filament\Resources\SiteStickers\Schemas\SiteStickerForm;
use App\Filament\Resources\SiteStickers\Tables\SiteStickersTable;
use App\Models\Sticker;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SiteStickerResource extends Resource
{
    protected static ?string $model = Sticker::class;

    protected static bool $shouldSkipAuthorization = true;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static ?int $navigationSort = 19;

    /** @return Builder<Sticker> The site's own: a group's are its administrators' to manage, on the member pages. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereNull('group_id');
    }

    public static function getModelLabel(): string
    {
        return __('Picture sticker');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Picture stickers');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Picture sticker settings');
    }

    public static function form(Schema $schema): Schema
    {
        return SiteStickerForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SiteStickersTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSiteStickers::route('/'),
            'create' => CreateSiteSticker::route('/create'),
            'edit' => EditSiteSticker::route('/{record}/edit'),
        ];
    }
}
