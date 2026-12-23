<?php

namespace App\Filament\Resources\GroupEvents\RelationManagers;

use App\Features\GroupEvent\Actions\RemoveParticipant;
use App\Models\GroupEventMember;
use Filament\Actions\DeleteAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class EventMembersRelationManager extends RelationManager
{
    protected static string $relationship = 'eventMembers';

    protected static bool $shouldSkipAuthorization = true;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Participants');
    }

    // Writable on the ViewRecord page so an admin can remove a participant (deletes the RSVP row).
    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->sortable(),

                TextColumn::make('member.name')
                    ->label(__('Member'))
                    ->default('-'),

                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->using(function (GroupEventMember $record): bool {
                        app(RemoveParticipant::class)($record);

                        return true;
                    }),
            ])
            ->modelLabel(__('Participant'))
            ->emptyStateHeading(__('No participants yet'))
            ->defaultSort('id', 'asc');
    }
}
