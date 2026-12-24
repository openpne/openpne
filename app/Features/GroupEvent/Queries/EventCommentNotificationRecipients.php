<?php

namespace App\Features\GroupEvent\Queries;

use App\Features\Block\BlockLookup;
use App\Features\GroupEvent\GroupEventAccess;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\Member;

/**
 * One entry per recipient, Reply winning when both apply. GroupEventAccess checks membership only,
 * so the either-direction block is applied here.
 */
class EventCommentNotificationRecipients
{
    /** Who hears of it as a reply: the one whose event it is. */
    public function author(GroupEvent $event, Member $commenter): ?Member
    {
        $author = $event->member;

        return $author !== null && ! $author->is($commenter) && $this->canReceive($author, $event, $commenter) ? $author : null;
    }

    /** @return list<int> who hears of it as related, before anybody's block, ban or access is looked at */
    public function coCommenterIds(GroupEvent $event, Member $commenter): array
    {
        return GroupEventComment::query()
            ->where('group_event_id', $event->getKey())
            ->whereNotNull('member_id')
            ->where('member_id', '!=', $commenter->getKey())
            ->when($event->member_id !== null, fn ($query) => $query->where('member_id', '!=', $event->member_id))
            ->distinct()
            ->pluck('member_id')
            ->map(intval(...))->all();
    }

    private function canReceive(Member $recipient, GroupEvent $event, Member $commenter): bool
    {
        return ! $recipient->is_login_rejected
            && GroupEventAccess::canViewEvent($event, $recipient)
            && ! BlockLookup::hasAnyBlockBetween($recipient, $commenter);
    }
}
