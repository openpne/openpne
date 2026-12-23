<?php

namespace App\Features\Friend;

use App\Models\Member;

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
    /**
     * For the caller's DB::transaction(). A message or a mention between the two holds their rows shared, sender
     * first, so it can meet this lock in the opposite order. This side has written nothing when it takes the
     * lock, so it is the one MySQL ends, and the next attempt waits for the other to commit.
     */
    public const ATTEMPTS = 3;

    /** Throws ModelNotFoundException for a member who has withdrawn meanwhile. */
    public static function acquire(Member ...$members): void
    {
        $ids = array_unique(array_map(fn (Member $member): int => (int) $member->getKey(), $members));
        sort($ids);

        // One row a query: with an IN list InnoDB may scan, and lock, the whole of a small table.
        foreach ($ids as $id) {
            Member::query()->select('id')->whereKey($id)->lockForUpdate()->firstOrFail();
        }
    }
}
