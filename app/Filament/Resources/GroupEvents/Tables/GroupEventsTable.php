<?php

namespace App\Filament\Resources\GroupEvents\Tables;

use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Filament\Support\CollatedSearch;
use App\Filament\Support\IdSearch;
use App\Models\GroupEvent;
use App\Support\Database\SearchCollation;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class GroupEventsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->searchable(query: IdSearch::exact())
                    ->sortable(),

                TextColumn::make('name')
                    ->label(__('Event Name'))
                    // The body is searched through this column rather than shown as one of its own.
                    ->searchable(query: fn (Builder $query, string $search): Builder => CollatedSearch::apply(CollatedSearch::apply($query, 'name', $search), 'body', $search, 'or'))
                    ->limit(40),

                TextColumn::make('group.name')
                    ->label(__('%Community%'))
                    ->searchable(query: CollatedSearch::on('group.name'))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => SearchCollation::orderBy(
                        $query,
                        DB::table('groups')->select('groups.name')->whereColumn('groups.id', 'group_events.group_id'),
                        $direction,
                    )),

                TextColumn::make('member.name')
                    ->label(__('Member'))
                    ->default('-') // author SET-NULL once the member withdraws
                    ->searchable(query: CollatedSearch::on('member.name')),

                TextColumn::make('open_date')
                    ->label(__('Event Date'))
                    ->date()
                    ->sortable(),

                TextColumn::make('event_members_count')
                    ->label(__('Participants'))
                    ->counts('eventMembers')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([
                ViewAction::make(),
                // Admin delete runs DeleteEvent's author-less core (event + comment image bytes purged);
                // return truthy or DeleteAction reports failure after a real delete.
                DeleteAction::make()
                    ->using(function (GroupEvent $record): bool {
                        app(DeleteEvent::class)->purge($record);

                        return true;
                    }),
            ])
            ->defaultSort('id', 'desc');
    }
}
