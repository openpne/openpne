<?php

declare(strict_types=1);

namespace App\Admin\Items;

use App\Models\GroupCategory;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;

/**
 * `parent_id` is not shown: nothing reads it, and a free choice of parent would allow a category to be
 * its own.
 *
 * @extends ItemsScreen<GroupCategory>
 */
final class GroupCategories extends ItemsScreen
{
    protected static int $navigationSort = 16;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function getNavigationGroup(): string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('%Community% category settings');
    }

    public static function itemLabel(): string
    {
        return __('%Community% Category');
    }

    public static function model(): string
    {
        return GroupCategory::class;
    }

    public static function formPage(): string
    {
        return 'group-category-form';
    }

    public function blank(string $tab): Model
    {
        return new GroupCategory(['name' => '', 'is_allow_member_group' => true, 'sort_order' => $this->lastPlace()]);
    }

    protected function row(Model $item): ItemRow
    {
        return new ItemRow($item->name, marks: [$item->is_allow_member_group ? __('Member-creatable') : null]);
    }

    protected function values(Model $item): array
    {
        return $item->only(['name', 'is_allow_member_group']);
    }

    public function rules(Model $item, array $values): array
    {
        return [
            'name' => ['required', 'string', 'max:64'],
            'is_allow_member_group' => ['required', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['name' => __('Name')];
    }

    public function save(Model $item, array $values, array $changed): void
    {
        $item->fill($values)->save();
    }
}
