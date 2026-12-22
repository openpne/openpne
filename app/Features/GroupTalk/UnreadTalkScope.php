<?php

namespace App\Features\GroupTalk;

use App\Models\GroupMessage;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;

/**
 * The counted set is the one the page shows: no per-row filter, so authors who have left the group
 * or blocked the viewer still count (docs/internals/group-talk.md, "Two different numbers").
 */
final class UnreadTalkScope
{
    /**
     * The boundary is bound as a value, never correlated to `group_members`: MySQL and MariaDB read
     * every message of the group for a correlated one (docs/internals/ordering.md, "Correlated reads").
     *
     * @param  EloquentBuilder<GroupMessage>  $messages
     * @return EloquentBuilder<GroupMessage>
     */
    public static function since(EloquentBuilder $messages, GroupTalkCursor $boundary, int $viewerId): EloquentBuilder
    {
        // Strictly after the cursor tuple: `created_at` alone cannot separate two messages written
        // in one second.
        $messages
            ->where('group_messages.created_at', '>=', $boundary->at)
            ->where(fn (EloquentBuilder $after) => $after
                ->where('group_messages.created_at', '>', $boundary->at)
                ->orWhere('group_messages.id', '>', $boundary->id));

        self::byOthers($messages, $viewerId);

        return $messages;
    }

    public static function byOthers(Builder $messages, int $viewerId): void
    {
        // The `IS NULL` arm is load-bearing: `member_id != ?` is UNKNOWN for a withdrawn author's
        // row, which would drop the messages the page still shows.
        $messages->where(fn (Builder $others) => $others
            ->whereNull('group_messages.member_id')
            ->orWhere('group_messages.member_id', '!=', $viewerId));
    }
}
