<?php

namespace App\Features\GroupTopic\Queries;

use App\Features\Block\BlockLookup;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;

/**
 * One entry per recipient, Reply winning when both apply. GroupTopicAccess checks membership only,
 * so the either-direction block is applied here; a withdrawn author or co-commenter carries a NULL
 * member_id and drops out naturally.
 */
class TopicCommentNotificationRecipients
{
    /** Who hears of it as a reply: the one whose topic it is. */
    public function author(GroupTopic $topic, Member $commenter): ?Member
    {
        $author = $topic->member;

        return $author !== null && ! $author->is($commenter) && $this->canReceive($author, $topic, $commenter) ? $author : null;
    }

    /** @return list<int> who hears of it as related, before anybody's block, ban or access is looked at */
    public function coCommenterIds(GroupTopic $topic, Member $commenter): array
    {
        return GroupTopicComment::query()
            ->where('group_topic_id', $topic->getKey())
            ->whereNotNull('member_id')
            ->where('member_id', '!=', $commenter->getKey())
            ->when($topic->member_id !== null, fn ($query) => $query->where('member_id', '!=', $topic->member_id))
            ->distinct()
            ->pluck('member_id')
            ->map(intval(...))->all();
    }

    private function canReceive(Member $recipient, GroupTopic $topic, Member $commenter): bool
    {
        return ! $recipient->is_login_rejected
            && GroupTopicAccess::canViewTopic($topic, $recipient)
            && ! BlockLookup::hasAnyBlockBetween($recipient, $commenter);
    }
}
