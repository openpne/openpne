<?php

namespace App\Filament\Resources\DiaryComments\Tables;

use App\Features\Diary\Actions\DeleteComment;
use App\Features\Diary\DiaryTitle;
use App\Filament\Resources\Diaries\DiaryResource;
use App\Filament\Support\CollatedSearch;
use App\Models\DiaryComment;
use Filament\Actions\DeleteAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DiaryCommentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),

                TextColumn::make('diary.title')
                    ->label(__('%Diary%'))
                    ->state(fn (DiaryComment $record): string => $record->diary === null ? '' : DiaryTitle::label($record->diary))
                    ->searchable(query: CollatedSearch::on('diary.title'))
                    ->limit(30)
                    // Jump to the parent diary in the diary list, searched by its title, or by id when it has none.
                    ->url(fn (DiaryComment $record): string => DiaryResource::getUrl('index', [
                        'tableSearch' => $record->diary === null ? '' : (DiaryTitle::own($record->diary) ?: (string) $record->diary->getKey()),
                    ])),

                TextColumn::make('member.name')
                    ->label(__('Member'))
                    ->default('-') // author SET-NULL once the member withdraws
                    ->searchable(query: CollatedSearch::on('member.name')),

                TextColumn::make('body')
                    ->label(__('Body'))
                    ->searchable(query: CollatedSearch::on('body'))
                    ->limit(60),

                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([
                // The panel guard authorizes, so purge() skips DeleteComment's author check; the truthy
                // return is required because DeleteAction reports failure on a falsy using() result.
                DeleteAction::make()
                    ->using(function (DiaryComment $record): bool {
                        app(DeleteComment::class)->purge($record);

                        return true;
                    }),
            ])
            ->defaultSort('id', 'desc');
    }
}
