<?php

declare(strict_types=1);

namespace App\Admin\Groups;

use App\Admin\Lists\AdminList;
use App\Admin\Lists\ListFilter;
use App\Features\Group\GroupRole;
use App\Filament\Support\CollatedSearch;
use App\Filament\Support\IdSearch;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupMember;
use App\Support\Database\SearchCollation;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** @extends AdminList<Group> */
final class GroupList extends AdminList
{
    protected function query(): Builder
    {
        return Group::query()->with(['category:id,name', 'managers.member:id,name'])->withCount('members');
    }

    protected function searches(): array
    {
        return [IdSearch::exact(), CollatedSearch::on('name')];
    }

    protected function sorts(): array
    {
        $by = static fn (string $column): Closure => static fn (Builder $query, string $direction) => $query->orderBy($column, $direction);

        return [
            'id' => $by('id'),
            'name' => static fn (Builder $query, string $direction) => SearchCollation::orderBy($query, 'name', $direction),
            'members' => $by('members_count'),
            'created_at' => $by('created_at'),
        ];
    }

    protected function filters(): array
    {
        return [
            ListFilter::choice(
                'category',
                __('Category'),
                GroupCategory::query()->orderBy('sort_order')->orderBy('id')->pluck('name', 'id')->all(),
                static fn (Builder $query, string $category) => $query->where('group_category_id', (int) $category),
            ),
            ListFilter::yesNo('default', __('Joined automatically on registration'), static fn (Builder $query, bool $yes) => $query->where('is_default', $yes)),
        ];
    }

    protected function row(Model $record): array
    {
        $names = static fn (GroupRole $role): array => $record->managers->where('role', $role)
            ->map(static fn (GroupMember $manager): ?string => $manager->member?->name)->filter()->values()->all();

        return [
            'id' => $record->id,
            'name' => $record->name,
            'category' => $record->category?->name,
            'admin' => $names(GroupRole::Admin)[0] ?? null,
            'subAdmins' => $names(GroupRole::SubAdmin),
            'members' => (int) $record->members_count,
            'policy' => __($record->register_policy->label()),
            'isDefault' => $record->is_default,
            'createdAt' => self::time($record->created_at),
        ];
    }
}
