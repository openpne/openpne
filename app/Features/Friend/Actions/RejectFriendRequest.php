<?php

namespace App\Features\Friend\Actions;

use App\Features\Friend\Exceptions\FriendActionException;
use App\Features\Friend\Exceptions\FriendActionFailure;
use App\Features\Friend\FriendRequestLock;
use App\Features\Friend\FriendRequestNotificationRows;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

class RejectFriendRequest
{
    public function __construct(private readonly FriendRequestNotificationRows $feedRows) {}

    public function __invoke(Member $rejecter, Member $requester): void
    {
        DB::transaction(function () use ($rejecter, $requester) {
            FriendRequestLock::acquire($rejecter, $requester);

            $deleted = DB::table('friend_requests')
                ->where('requester_id', $requester->getKey())
                ->where('target_id', $rejecter->getKey())
                ->delete();

            if ($deleted === 0) {
                throw new FriendActionException(FriendActionFailure::RequestNotFound);
            }

            $this->feedRows->markAnswered((int) $rejecter->getKey(), (int) $requester->getKey());
        }, attempts: FriendRequestLock::ATTEMPTS);
    }
}
