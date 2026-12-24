<?php

namespace App\Features\Group;

use App\Features\Block\BlockLookup;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;

/**
 * Who a topic, an event or a comment on one may be announced to, asked when the notification is
 * queued and again in its `shouldSend()` (docs/internals/notifications.md, "Delivery-time re-checks").
 * Board access knows nothing of blocks, so the either-direction block is applied here.
 */
final class GroupBoardNotificationEligibility
{
    public static function canReceive(Member $recipient, GroupTopic|GroupEvent $post, Member $actor): bool
    {
        return ! $recipient->is_login_rejected
            && ($post instanceof GroupTopic
                ? GroupTopicAccess::canViewTopic($post, $recipient)
                : GroupEventAccess::canViewEvent($post, $recipient))
            && ! BlockLookup::hasAnyBlockBetween($recipient, $actor);
    }

    /** A broadcast goes to the group's members, whoever else its board is open to. */
    public static function canReceiveBroadcast(Member $recipient, GroupTopic|GroupEvent $post, Member $actor): bool
    {
        return GroupMembership::isMember($post->group, $recipient)
            && self::canReceive($recipient, $post, $actor);
    }
}
