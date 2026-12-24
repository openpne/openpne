<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteReactions;

use App\Filament\Resources\SiteReactions\Pages\CreateSiteReaction;
use App\Filament\Resources\SiteReactions\Pages\EditSiteReaction;
use App\Filament\Resources\SiteReactions\Pages\ListSiteReactions;
use App\Filament\Resources\SiteReactions\Schemas\SiteReactionForm;
use App\Filament\Resources\SiteReactions\Tables\SiteReactionsTable;
use App\Models\SiteReaction;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class SiteReactionResource extends Resource
{
    protected static ?string $model = SiteReaction::class;

    protected static bool $shouldSkipAuthorization = true;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFaceSmile;

    protected static ?int $navigationSort = 17;

    public static function getModelLabel(): string
    {
        return __('Reaction');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Reactions');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Reaction settings');
    }

    public static function form(Schema $schema): Schema
    {
        return SiteReactionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SiteReactionsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSiteReactions::route('/'),
            'create' => CreateSiteReaction::route('/create'),
            'edit' => EditSiteReaction::route('/{record}/edit'),
        ];
    }
}
