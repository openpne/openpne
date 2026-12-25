<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Features\DirectMessage\ConversationScope;
use App\Models\DirectMessage;
use App\Models\Member;

/** For the tools that open or continue a conversation with one member. */
trait ChecksWhoMayBeWrittenTo
{
    /** Yourself and an id naming nobody answer alike, as the conversation screen 404s both. */
    protected static function counterpart(Member $viewer, int $memberId): ?Member
    {
        $member = Member::query()->find($memberId);

        return $member === null || $viewer->is($member) ? null : $member;
    }

    /**
     * Who an AI account may write to: its owner, and a member who has written to it first. A person
     * chooses whom to write to; an agent holding a token could otherwise open a conversation with
     * every member of the site, and a direct message is the one surface with no room to leave.
     */
    protected static function mayWrite(Member $sender, Member $recipient): bool
    {
        if (! $sender->isAiAccount() || (int) $sender->owner_member_id === (int) $recipient->getKey()) {
            return true;
        }

        return ConversationScope::apply(DirectMessage::query(), $sender, $recipient)
            ->where('sender_id', $recipient->getKey())
            ->exists();
    }
}
