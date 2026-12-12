<?php

namespace App\Upgrade\Steps;

use App\Upgrade\Column;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;

/**
 * OpenPNE 3 `community_category` → OpenPNE 4 `group_categories`, a flat master. OpenPNE 3 stored a
 * NestedSet tree with a synthetic root at lft=1 that is never a selectable category, so the root is
 * dropped and the tree columns are not carried (parent_id stays null).
 */
class GroupCategoryUpgrade extends UpgradeStep
{
    protected string $source = 'community_category';

    protected string $target = 'group_categories';

    public function columns(): array
    {
        return [
            'id' => Column::source('id'),
            'name' => Column::source('name'),
            'is_allow_member_group' => Column::source('is_allow_member_community'),
            'sort_order' => Column::expr($this->flatSortOrder(), uses: ['tree_key', 'sort_order', 'id']),
            'created_at' => Column::source('created_at'),
            'updated_at' => Column::source('updated_at'),
        ];
    }

    /**
     * OpenPNE 3's admin numbered each root's children from 0 on their own, and listed them root by root
     * (CommunityCategoryTable::getAllChildren()), so the flat order is renumbered in that sequence; a child
     * whose root is gone, which OpenPNE 3 never listed, goes last.
     */
    private function flatSortOrder(): string
    {
        $root = 'FROM '.SourceRef::table('community_category').' AS `root_row`'
            .' WHERE `root_row`.`id` = `community_category`.`tree_key` AND `root_row`.`lft` = 1';

        return '(ROW_NUMBER() OVER (ORDER BY'
            ." NOT EXISTS (SELECT 1 {$root}),"
            ." (SELECT `root_row`.`sort_order` {$root}),"
            .' `community_category`.`tree_key`, `community_category`.`sort_order`, `community_category`.`id`) - 1) * 10';
    }

    public function filter(): ?string
    {
        // Drop the synthetic root; only lft>1 children are real, selectable categories.
        return 'lft > 1';
    }

    public function filterColumns(): array
    {
        return ['lft'];
    }

    public function targetDefaults(): array
    {
        // New flat-hierarchy column with no OpenPNE 3 NestedSet equivalent; rely on the null default.
        return ['parent_id'];
    }

    public function gaps(): array
    {
        return [
            'tree_key' => 'NestedSet tree key; OpenPNE 4 categories are flat, ordered root by root (sort_order).',
            'rgt' => 'NestedSet right bound; the tree is dropped.',
            'level' => 'NestedSet depth; the tree is dropped.',
        ];
    }
}
