<?php

namespace App\Features\Timeline\Queries;

use App\Features\Timeline\TimelineNotificationEligibility;
use App\Models\Member;
use App\Models\TimelinePost;

/**
 * Who a new reply notifies: the thread root's author (Reply) and the distinct other repliers
 * (Related), one entry per recipient with Reply winning when both apply. The members the reply
 * mentions are excluded by the caller's snapshot, which is what makes the precedence
 * Mention > Reply > Related.
 */
class TimelineReplyNotificationRecipients
{
    /**
     * Who hears of it as a reply: the thread root's author.
     *
     * @param  list<int>  $excludeMemberIds  members already notified about this reply (its @mentions)
     */
    public function owner(TimelinePost $reply, Member $replier, array $excludeMemberIds = []): ?Member
    {
        $owner = $reply->parent?->member;

        return $owner !== null
            && ! in_array((int) $owner->getKey(), $excludeMemberIds, true)
            && TimelineNotificationEligibility::canReceive($owner, $reply, $replier) ? $owner : null;
    }

    /**
     * @param  list<int>  $excludeMemberIds
     * @return list<int> who hears of it as related, before anybody's block, ban or access is looked at
     */
    public function coReplierIds(TimelinePost $reply, Member $replier, array $excludeMemberIds = []): array
    {
        $root = $reply->parent;
        if ($root === null) {
            return [];
        }

        // A withdrawn member's posts cascade away, so there is no null author to filter here.
        return TimelinePost::query()
            ->where('in_reply_to_id', $root->getKey())
            ->where('member_id', '!=', $replier->getKey())
            ->where('member_id', '!=', $root->member_id)
            ->whereIntegerNotInRaw('member_id', $excludeMemberIds)
            ->distinct()
            ->pluck('member_id')
            ->map(intval(...))->all();
    }
}
