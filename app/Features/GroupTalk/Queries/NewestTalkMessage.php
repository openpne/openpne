<?php

namespace App\Features\GroupTalk\Queries;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class NewestTalkMessage
{
    /**
     * A group's newest message as a correlated subselect, one index read a group. The leading
     * `group_id` in the order changes no row: without it MySQL sorts the group's messages, or walks
     * the site-wide index (docs/internals/ordering.md, "Correlated reads").
     *
     * @param  string|list<string>  $columns
     * @param  string  $groupColumn  the qualified group id of the outer query
     */
    public static function of(string $groupColumn, string|array $columns): Builder
    {
        return DB::table('group_messages')
            ->select($columns)
            ->whereColumn('group_messages.group_id', $groupColumn)
            ->orderByDesc('group_messages.group_id')
            ->orderByDesc('group_messages.created_at')
            ->orderByDesc('group_messages.id')
            ->limit(1);
    }
}
