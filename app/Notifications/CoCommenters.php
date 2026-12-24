<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The members of a thread a new comment is told to, whatever the thread hangs on: not banned, and with
 * no block in either direction against its author. Whether each may still open the page is the caller's to ask.
 *
 * Read for the whole thread at once, settings included, because the commenter waits for it: asked
 * member by member it was four queries for each.
 */
final class CoCommenters
{
    /**
     * @param  Collection<int, int>  $memberIds
     * @return EloquentCollection<int, Member>
     */
    public static function reachedBy(Collection $memberIds, Member $author): EloquentCollection
    {
        if ($memberIds->isEmpty()) {
            return new EloquentCollection;
        }

        $query = Member::query()
            ->whereIntegerInRaw('id', $memberIds)
            ->where('is_login_rejected', false)
            ->with('notificationSettings')
            ->orderBy('id');

        BlockLookup::excludeBlockedBetween($query, $author, 'members.id');

        return $query->get();
    }
}
