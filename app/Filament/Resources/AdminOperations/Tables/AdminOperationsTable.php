<?php

namespace App\Filament\Resources\AdminOperations\Tables;

use App\Features\AdminOperations\AdminOperationCategory;
use App\Features\AdminOperations\AdminOperationText;
use App\Models\AdminOperation;
use App\Models\Member;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AdminOperationsTable
{
    /** The filter's value for what no administrator did, but a command on the server. */
    private const COMMAND = 'command';

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->known()->with(['actor', 'member']))
            ->columns([
                TextColumn::make('created_at')
                    ->label(__('Date and time'))
                    ->dateTime(),

                // The id as well: a name can be changed to another administrator's.
                TextColumn::make('actor')
                    ->label(__('Administrator'))
                    ->getStateUsing(fn (AdminOperation $record): string => AdminOperationText::actor($record))
                    ->description(fn (AdminOperation $record): ?string => $record->actor === null ? null : 'ID: '.$record->actor_id),

                TextColumn::make('operation')
                    ->label(__('Operation'))
                    ->getStateUsing(fn (AdminOperation $record): string => AdminOperationText::headline($record))
                    ->description(fn (AdminOperation $record): ?string => AdminOperationText::note($record))
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('actor')
                    ->label(__('Administrator'))
                    ->options(fn (): array => self::actors())
                    ->query(fn (Builder $query, array $data): Builder => match (true) {
                        ($data['value'] ?? '') === '' => $query,
                        $data['value'] === self::COMMAND => $query->whereNull('actor_id'),
                        default => $query->where('actor_id', (int) $data['value']),
                    }),

                SelectFilter::make('category')
                    ->label(__('Type'))
                    ->options(array_combine(
                        array_column(AdminOperationCategory::cases(), 'value'),
                        array_map(static fn (AdminOperationCategory $category): string => $category->label(), AdminOperationCategory::cases()),
                    ))
                    ->query(fn (Builder $query, array $data): Builder => ($category = AdminOperationCategory::tryFrom((string) ($data['value'] ?? ''))) === null
                        ? $query
                        : $query->whereIn('operation', $category->operations())),
            ])
            ->stackedOnMobile()
            ->emptyStateHeading(__('No operations yet'))
            ->defaultSort('id', 'desc');
    }

    /** @return array<int|string, string> */
    private static function actors(): array
    {
        $ids = AdminOperation::query()->distinct()->orderBy('actor_id')->pluck('actor_id');
        $members = Member::whereKey($ids->filter()->all())->get()->keyBy('id');

        $options = [];
        foreach ($ids as $id) {
            $options[$id ?? self::COMMAND] = $id === null ? __('Command on the server') : AdminOperationText::member($members->get($id), $id);
        }

        return $options;
    }
}
