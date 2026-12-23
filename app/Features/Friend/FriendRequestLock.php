<?php

namespace App\Features\Friend;

use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * Holds the members' own rows until the transaction ends, so changes between the same two members run one
 * after the other. Not the pair's `friend_requests` rows: locking a row that does not exist yet locks only the
 * gap it would go in, which two requests can hold at once, and each insert then waits for the other (a deadlock).
 *
 * Pass every member the transaction is about in one call: rows are taken in id order, so two callers never wait
 * on each other in opposite order.
 */
class FriendRequestLock
{
    public static function acquire(Member ...$members): void
    {
        $ids = array_unique(array_map(fn (Member $member): int => (int) $member->getKey(), $members));
        sort($ids);

        // One row a query: with an IN list InnoDB may scan, and lock, the whole of a small table.
        foreach ($ids as $id) {
            DB::table('members')->where('id', $id)->lockForUpdate()->value('id');
        }
    }
}
