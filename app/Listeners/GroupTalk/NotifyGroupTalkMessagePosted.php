<?php

namespace App\Listeners\GroupTalk;

use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\GroupTalk\Queries\RepliedToMember;
use App\Jobs\BroadcastGroupMessagePosted;

/**
 * Queued because the audience is the whole room, with a delay so a member reading right now marks it read
 * first. Whom the message names or replies to crosses to the job as a snapshot, never a set re-derived later:
 * they are told by a notification of their own.
 */
class NotifyGroupTalkMessagePosted
{
    public function __construct(private readonly RepliedToMember $repliedTo) {}

    public function handleMessagePosted(GroupMessagePosted $event): void
    {
        $repliedTo = ($this->repliedTo)($event);
        $addressed = [...$event->mentionedMemberIds, ...($repliedTo === null ? [] : [(int) $repliedTo->getKey()])];

        BroadcastGroupMessagePosted::dispatch((int) $event->message->getKey(), $addressed)
            ->delay(now()->addSeconds(BroadcastGroupMessagePosted::GRACE_SECONDS));
    }
}
