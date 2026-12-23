<?php

namespace App\Features\Friend\Actions;

use App\Features\Block\BlockLookup;
use App\Features\Friend\Events\FriendRequestAccepted;
use App\Features\Friend\Events\FriendRequested;
use App\Features\Friend\Exceptions\FriendActionException;
use App\Features\Friend\Exceptions\FriendActionFailure;
use App\Features\Friend\FriendRequestLock;
use App\Models\Member;
use App\Support\RequestRepeatLimit;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;

class SendFriendRequest
{
    public function __invoke(Member $requester, Member $target, ?string $note = null): void
    {
        if ($requester->is($target)) {
            throw new FriendActionException(FriendActionFailure::SelfFriendship);
        }

        DB::transaction(function () use ($requester, $target, $note) {
            FriendRequestLock::acquire($requester, $target);

            if ($requester->isFriendsWith($target)) {
                throw new FriendActionException(FriendActionFailure::AlreadyFriends);
            }

            if (BlockLookup::hasAnyBlockBetween($requester, $target)) {
                throw new FriendActionException(FriendActionFailure::Blocked);
            }

            if ($requester->hasPendingRequestFrom($target)) {
                $this->autoAccept($requester, $target);

                return;
            }

            if ($target->hasPendingRequestFrom($requester)) {
                throw new FriendActionException(FriendActionFailure::DuplicateRequest);
            }

            // Nothing signs in as an AI account to accept or reject, so the request would wait forever.
            if ($target->isAiAccount()) {
                throw new FriendActionException(FriendActionFailure::AiAccount);
            }

            DB::table('friend_requests')->insert([
                'requester_id' => $requester->getKey(),
                'target_id' => $target->getKey(),
                'note' => $note,
                'created_at' => now(),
            ]);

            $wait = RequestRepeatLimit::spend('friend', $requester->getKey(), $target->getKey());
            if ($wait > 0) {
                throw new FriendActionException(FriendActionFailure::TooManyRequests, $wait);
            }

            FriendRequested::dispatch($requester, $target);
        }, attempts: FriendRequestLock::ATTEMPTS);
    }

    private function autoAccept(Member $requester, Member $originalRequester): void
    {
        DB::table('friend_requests')
            ->where('requester_id', $originalRequester->getKey())
            ->where('target_id', $requester->getKey())
            ->delete();

        // One timestamp for both halves of the mirror: two now() calls straddling a second boundary
        // would date the same friendship differently depending on the direction read.
        $at = now();

        DB::table('friendships')->insert([
            ['member_id' => $requester->getKey(), 'friend_id' => $originalRequester->getKey(), 'created_at' => $at],
            ['member_id' => $originalRequester->getKey(), 'friend_id' => $requester->getKey(), 'created_at' => $at],
        ]);

        FriendRequestAccepted::dispatch($originalRequester, $requester);

        ViewerRelations::flush();
    }
}
