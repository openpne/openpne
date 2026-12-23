<?php

namespace App\Features\Friend\Actions;

use App\Features\Friend\Exceptions\FriendActionException;
use App\Features\Friend\Exceptions\FriendActionFailure;
use App\Features\Friend\FriendRequestLock;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/**
 * The target's notification rows are left as they are: marking them read here would also mark the
 * row of a request re-sent right after.
 */
class CancelFriendRequest
{
    public function __invoke(Member $requester, Member $target): void
    {
        DB::transaction(function () use ($requester, $target) {
            FriendRequestLock::acquire($requester, $target);

            $deleted = DB::table('friend_requests')
                ->where('requester_id', $requester->getKey())
                ->where('target_id', $target->getKey())
                ->delete();

            if ($deleted === 0) {
                throw new FriendActionException(FriendActionFailure::RequestNotFound);
            }
        }, attempts: FriendRequestLock::ATTEMPTS);
    }
}
