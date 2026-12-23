<?php

namespace App\Filament\Resources\Groups\Tables;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Group\Actions\AddAllMembers;
use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Filament\Support\CollatedSearch;
use App\Filament\Support\IdSearch;
use App\Filament\Support\PanelActor;
use App\Models\Group;
use App\Models\GroupMember;
use App\Support\Database\SearchCollation;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class GroupsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['category', 'managers.member:id,name']))
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->searchable(query: IdSearch::exact())
                    ->sortable(),

                TextColumn::make('name')
                    ->label(__('Name'))
                    ->searchable(query: CollatedSearch::on('name'))
                    ->limit(40),

                TextColumn::make('category.name')
                    ->label(__('Category'))
                    ->default('-'),

                TextColumn::make('admin')
                    ->label(__('Admin'))
                    ->getStateUsing(fn (Group $record): ?string => $record->managers->firstWhere('role', GroupRole::Admin)?->member?->name)
                    ->default('-'),

                TextColumn::make('sub_admins')
                    ->label(__('Sub-admin'))
                    ->getStateUsing(fn (Group $record): array => $record->managers
                        ->where('role', GroupRole::SubAdmin)
                        ->map(fn (GroupMember $m): ?string => $m->member?->name)
                        ->filter()
                        ->values()
                        ->all())
                    ->default('-'),

                TextColumn::make('members_count')
                    ->label(__('Member count'))
                    ->counts('members')
                    ->sortable(),

                TextColumn::make('register_policy')
                    ->label(__('Join policy'))
                    ->badge()
                    ->formatStateUsing(fn (JoinPolicy $state): string => __($state->label())),

                IconColumn::make('is_default')
                    ->label(__('Joined automatically on registration'))
                    ->boolean()
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('group_category_id')
                    ->label(__('Category'))
                    ->relationship('category', 'name', fn (Builder $query): Builder => $query->orderBy('sort_order')->tap(fn ($q) => SearchCollation::orderBy($q, 'name'))->orderBy('id')),

                TernaryFilter::make('is_default')
                    ->label(__('Joined automatically on registration')),
            ])
            ->recordActions([
                EditAction::make(),

                Action::make('toggleDefault')
                    ->label(fn (Group $record): string => $record->is_default ? __('Stop joining automatically on registration') : __('Join automatically on registration'))
                    ->icon(Heroicon::OutlinedStar)
                    ->requiresConfirmation()
                    ->modalDescription(fn (Group $record): string => $record->is_default
                        ? __('Members who register from now on no longer start out in this %community%. Current members stay.')
                        : __('Members who register from now on start out in this %community%. Members already registered are not added; use Add all members for them.'))
                    ->action(function (Group $record): void {
                        $record->update(['is_default' => ! $record->is_default]);
                        app(RecordAdminOperation::class)(
                            $record->is_default ? AdminOperationType::GroupMadeDefault : AdminOperationType::GroupUnmadeDefault,
                            PanelActor::current(),
                            subject: AdminOperationSubject::Group,
                            subjectId: (int) $record->getKey(),
                            details: ['name' => $record->name],
                        );
                        Notification::make()->success()->title(__('Saved'))->send();
                    }),

                Action::make('addAllMembers')
                    ->label(__('Add all members'))
                    ->icon(Heroicon::OutlinedUserPlus)
                    ->requiresConfirmation()
                    ->modalDescription(__('Add every member who is not already in this %community%. This may take a while on large sites.'))
                    ->action(function (Group $record): void {
                        $added = app(AddAllMembers::class)($record);
                        if ($added > 0) {
                            app(RecordAdminOperation::class)(
                                AdminOperationType::GroupMembersAdded,
                                PanelActor::current(),
                                subject: AdminOperationSubject::Group,
                                subjectId: (int) $record->getKey(),
                                details: ['name' => $record->name, 'count' => $added],
                            );
                        }
                        Notification::make()
                            ->success()
                            ->title(__('Members added'))
                            ->body($added === 1 ? __('1 member added.') : __(':count members added.', ['count' => $added]))
                            ->send();
                    }),
                // Admin delete runs DeleteGroup's author-less core (purges the group's header, talk and
                // nested topic/event/comment image bytes); return truthy or DeleteAction reports failure.
                DeleteAction::make()
                    ->using(function (Group $record): bool {
                        app(DeleteGroup::class)->purge($record);

                        return true;
                    }),
            ])
            ->defaultSort('id', 'desc');
    }
}
