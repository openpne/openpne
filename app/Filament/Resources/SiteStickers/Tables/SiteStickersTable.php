<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteStickers\Tables;

use App\Features\Stickers\Actions\DeleteSticker;
use App\Filament\Support\PanelOperationRecorder;
use App\Models\Sticker;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SiteStickersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('file'))
            ->columns([
                ImageColumn::make('picture')
                    ->label(__('Image'))
                    ->state(fn (Sticker $record): ?string => $record->file?->thumbnailUrl(180, 180))
                    ->imageSize(72)
                    ->extraImgAttributes(['alt' => '', 'style' => 'object-fit: contain']),

                TextColumn::make('name')
                    ->label(__('Name')),

                ToggleColumn::make('is_enabled')
                    ->label(__('Members can choose it'))
                    ->beforeStateUpdated(fn (Sticker $record) => app(PanelOperationRecorder::class)->editing($record))
                    ->afterStateUpdated(fn (Sticker $record) => app(PanelOperationRecorder::class)->saved($record, false)),
            ])
            ->recordActions([
                EditAction::make(),
                self::deleteAction(),
            ])
            ->paginated(false)
            ->reorderable('sort_order')
            ->defaultSort('sort_order');
    }

    /** Through the action so the File goes with the row. */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription(__('Messages already sent as it show its name instead. To keep them as they are, switch it off instead.'))
            ->action(function (DeleteAction $action, Sticker $record): void {
                app(DeleteSticker::class)($record);
                $action->success();
            });
    }
}
