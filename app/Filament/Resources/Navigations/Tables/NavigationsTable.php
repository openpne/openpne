<?php

namespace App\Filament\Resources\Navigations\Tables;

use App\Models\Navigation;
use App\Services\NavigationService;
use App\Support\NavigationHidden;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class NavigationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('sort_order')
                    ->label(__('Sort Order'))
                    ->sortable(),

                TextColumn::make('caption')
                    ->label(__('Caption'))
                    ->getStateUsing(fn (Navigation $record): string => $record->getCaption(Navigation::translationLang(app()->getLocale()))),

                TextColumn::make('uri')
                    ->label(__('Link'))
                    ->wrap(),

                // Surfaces an item the renderer hides, such as an OpenPNE 3 value the upgrade could
                // not convert (still an @route / module/action token).
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->color('danger')
                    ->getStateUsing(fn (Navigation $record): ?string => match (app(NavigationService::class)->hiddenFrom($record->type, $record->uri)) {
                        NavigationHidden::BrokenLink => __('Not shown: fix the link'),
                        NavigationHidden::FeatureOff => __('Not shown: the feature is off'),
                        null => null,
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->reorderable('sort_order')
            ->defaultSort('sort_order');
    }
}
