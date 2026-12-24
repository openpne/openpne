<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * The members of a thread a new comment is told to, whatever the thread hangs on: not banned, and with
 * no block in either direction against its author. Whether each may still open the page is the caller's to ask.
 */
final class CoCommenters
{
    /**
     * @param  list<int>  $memberIds
     * @return Builder<Member>
     */
    public static function reachedBy(array $memberIds, Member $author): Builder
    {
        $query = Member::query()
            ->whereIntegerInRaw('id', $memberIds)
            ->where('is_login_rejected', false);

        BlockLookup::excludeBlockedBetween($query, $author, 'members.id');

        return $query;
    }
}
