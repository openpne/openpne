<?php

namespace App\Features\Block\Actions;

use App\Features\Block\Exceptions\BlockActionException;
use App\Features\Block\Exceptions\BlockActionFailure;
use App\Features\Friend\FriendRequestLock;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;

class BlockMember
{
    public function __invoke(Member $blocker, Member $target): void
    {
        if ($blocker->is($target)) {
            throw new BlockActionException(BlockActionFailure::SelfBlock);
        }

        DB::transaction(function () use ($blocker, $target) {
            // Serializes against concurrent friend-request mutations for this pair:
            // Send/Accept take the same lock and re-check block state after acquiring
            // it, so the cleanup below cannot interleave with them. (Does not lock
            // member_blocks itself; the PK + insertOrIgnore handles duplicate blocks.)
            // The block reaches the target's AI accounts too (BlockLookup), so their pairs are severed
            // with it, and every pair is locked ahead of the first write.
            $reached = [$target, ...$target->aiAccounts()->orderBy('id')->get()];
            FriendRequestLock::acquire($blocker, ...$reached);

            $inserted = DB::table('member_blocks')->insertOrIgnore([
                'blocker_id' => $blocker->getKey(),
                'blocked_id' => $target->getKey(),
                'created_at' => now(),
            ]);

            if ($inserted === 0) {
                throw new BlockActionException(BlockActionFailure::AlreadyBlocked);
            }

            foreach ($reached as $member) {
                $this->severFriendGraph($blocker, $member);
            }
        }, attempts: FriendRequestLock::ATTEMPTS);

        ViewerRelations::flush();
    }

    private function severFriendGraph(Member $blocker, Member $target): void
    {
        $aId = $blocker->getKey();
        $bId = $target->getKey();

        PasswordHelper::sever((int) $aId, (int) $bId);

        DB::table('friendships')
            ->where(function ($q) use ($aId, $bId) {
                $q->where('member_id', $aId)->where('friend_id', $bId);
            })
            ->orWhere(function ($q) use ($aId, $bId) {
                $q->where('member_id', $bId)->where('friend_id', $aId);
            })
            ->delete();

        DB::table('friend_requests')
            ->where(function ($q) use ($aId, $bId) {
                $q->where('requester_id', $aId)->where('target_id', $bId);
            })
            ->orWhere(function ($q) use ($aId, $bId) {
                $q->where('requester_id', $bId)->where('target_id', $aId);
            })
            ->delete();
    }
}
