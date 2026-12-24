<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteReactions\Tables;

use App\Features\Reactions\Actions\DeleteSiteReaction;
use App\Features\Reactions\ReactionEffect;
use App\Features\Reactions\ReactionKind;
use App\Filament\Support\PanelOperationRecorder;
use App\Models\SiteReaction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SiteReactionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('file'))
            ->columns([
                ViewColumn::make('name')
                    ->label(__('Reaction'))
                    ->view('filament.resources.site-reactions.face-column'),

                TextColumn::make('effect')
                    ->label(__('Effect when pressed'))
                    ->formatStateUsing(fn (ReactionEffect $state): string => $state->label()),

                ToggleColumn::make('is_enabled')
                    ->label(__('Members can choose it'))
                    ->beforeStateUpdated(fn (SiteReaction $record) => app(PanelOperationRecorder::class)->editing($record))
                    ->afterStateUpdated(fn (SiteReaction $record) => app(PanelOperationRecorder::class)->saved($record, false)),
            ])
            ->recordActions([
                EditAction::make(),
                self::deleteAction(),
            ])
            ->paginated(false)
            ->reorderable('sort_order')
            ->defaultSort('sort_order');
    }

    /** Through the action so the File and what was given go with the row. */
    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->visible(fn (SiteReaction $record): bool => $record->kind !== ReactionKind::Emoji)
            ->modalDescription(__('It is also taken away from everything members gave it to. To keep those, switch it off instead.'))
            ->action(function (DeleteAction $action, SiteReaction $record): void {
                app(DeleteSiteReaction::class)($record);
                $action->success();
            });
    }
}
