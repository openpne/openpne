<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteLinks;

use App\Filament\Resources\SiteLinks\Pages\ListSiteLinks;
use App\Site\SiteLink;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SiteLinkResource extends Resource
{
    protected static ?string $model = SiteLink::class;

    protected static bool $shouldSkipAuthorization = true;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(100),
            TextInput::make('url')->required()->url()->maxLength(255),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('title'), TextColumn::make('url')])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ListSiteLinks::route('/')];
    }
}
