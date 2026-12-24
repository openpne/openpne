<?php

namespace App\Features\Diary\Queries;

use App\Features\Block\BlockLookup;
use App\Features\Diary\DiaryAccess;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;

/**
 * Who a new diary comment notifies: the owner (Reply) and the distinct co-commenters (Related), one
 * entry per recipient with Reply winning when both apply. Each is judged as of now — unbanned, able
 * to view the diary, and no block in either direction against the commenter.
 */
class DiaryCommentNotificationRecipients
{
    /** Who hears of it as a reply: the one whose diary it is. */
    public function owner(Diary $diary, Member $commenter): ?Member
    {
        $owner = $diary->member;

        return $owner !== null && ! $owner->is($commenter) && $this->canReceive($owner, $diary, $commenter) ? $owner : null;
    }

    /** @return list<int> who hears of it as related, before anybody's block, ban or access is looked at */
    public function coCommenterIds(Diary $diary, Member $commenter): array
    {
        return DiaryComment::query()
            ->where('diary_id', $diary->getKey())
            ->whereNotNull('member_id')
            ->where('member_id', '!=', $commenter->getKey())
            ->when($diary->member_id !== null, fn ($query) => $query->where('member_id', '!=', $diary->member_id))
            ->distinct()
            ->pluck('member_id')
            ->map(intval(...))->all();
    }

    private function canReceive(Member $recipient, Diary $diary, Member $commenter): bool
    {
        return ! $recipient->is_login_rejected
            && DiaryAccess::canView($recipient, $diary)
            && ! BlockLookup::hasAnyBlockBetween($recipient, $commenter);
    }
}
