<?php

declare(strict_types=1);

namespace App\Admin\Operations;

use App\Admin\Lists\AdminList;
use App\Admin\Lists\ListFilter;
use App\Features\AdminOperations\AdminOperationCategory;
use App\Features\AdminOperations\AdminOperationText;
use App\Models\AdminOperation;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** @extends AdminList<AdminOperation> */
final class OperationList extends AdminList
{
    /** The filter's value for what no administrator did, but a command on the server. */
    private const string COMMAND = 'command';

    /** @var array<int|string, string>|null read once, though the filters are asked for twice */
    private ?array $actors = null;

    protected function query(): Builder
    {
        return AdminOperation::query()->known()->with(['actor', 'member']);
    }

    protected function searches(): array
    {
        return [];
    }

    protected function sorts(): array
    {
        return [];
    }

    protected function filters(): array
    {
        return [
            ListFilter::choice('actor', __('Administrator'), $this->actors(), static fn (Builder $query, string $actor) => $actor === self::COMMAND
                ? $query->whereNull('actor_id')
                : $query->where('actor_id', (int) $actor)),
            ListFilter::choice(
                'category',
                __('Type'),
                array_combine(
                    array_column(AdminOperationCategory::cases(), 'value'),
                    array_map(static fn (AdminOperationCategory $category): string => $category->label(), AdminOperationCategory::cases()),
                ),
                static fn (Builder $query, string $category) => $query->whereIn('operation', AdminOperationCategory::from($category)->operations()),
            ),
        ];
    }

    protected function row(Model $record): array
    {
        return [
            'id' => $record->id,
            'createdAt' => self::time($record->created_at),
            'actor' => AdminOperationText::actor($record),
            // A name can be changed to another administrator's.
            'actorId' => $record->actor === null ? null : $record->actor_id,
            'operation' => AdminOperationText::headline($record),
            'note' => AdminOperationText::note($record),
        ];
    }

    /** @return array<int|string, string> */
    private function actors(): array
    {
        if ($this->actors === null) {
            $ids = AdminOperation::query()->distinct()->orderBy('actor_id')->pluck('actor_id');
            $members = Member::whereKey($ids->filter()->all())->get()->keyBy('id');

            $this->actors = [];
            foreach ($ids as $id) {
                $this->actors[$id ?? self::COMMAND] = $id === null ? __('Command on the server') : AdminOperationText::member($members->get($id), $id);
            }
        }

        return $this->actors;
    }
}
