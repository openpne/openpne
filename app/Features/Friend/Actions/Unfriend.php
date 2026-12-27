<?php

namespace App\Features\Friend\Actions;

use App\Features\Friend\Exceptions\FriendActionException;
use App\Features\Friend\Exceptions\FriendActionFailure;
use App\Features\Friend\FriendRequestLock;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;

class Unfriend
{
    public function __invoke(Member $member, Member $other): void
    {
        if ($member->is($other)) {
            throw new FriendActionException(FriendActionFailure::NotFriends);
        }

        DB::transaction(function () use ($member, $other) {
            // Waits for an accept in progress: under READ COMMITTED the delete could otherwise see one of its two rows and leave the other.
            FriendRequestLock::acquire($member, $other);

            $aId = $member->getKey();
            $bId = $other->getKey();

            $deleted = DB::table('friendships')
                ->where(function ($q) use ($aId, $bId) {
                    $q->where('member_id', $aId)->where('friend_id', $bId);
                })
                ->orWhere(function ($q) use ($aId, $bId) {
                    $q->where('member_id', $bId)->where('friend_id', $aId);
                })
                ->delete();

            if ($deleted === 0) {
                throw new FriendActionException(FriendActionFailure::NotFriends);
            }
            PasswordHelper::sever((int) $aId, (int) $bId);
        }, attempts: FriendRequestLock::ATTEMPTS);

        ViewerRelations::flush();
    }
}
