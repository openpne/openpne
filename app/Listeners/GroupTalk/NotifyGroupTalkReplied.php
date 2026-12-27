<?php

declare(strict_types=1);

namespace App\Listeners\GroupTalk;

use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Features\GroupTalk\GroupTalkNotificationEligibility;
use App\Features\GroupTalk\Queries\RepliedToMember;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;

class NotifyGroupTalkReplied
{
    public function __construct(private readonly RepliedToMember $repliedTo) {}

    public function handleMessagePosted(GroupMessagePosted $event): void
    {
        $member = ($this->repliedTo)($event);

        if ($member !== null && GroupTalkNotificationEligibility::canReceiveMention($member, $event->message->group, $event->author)) {
            $member->notify(GroupTalkMentionedNotification::ofReply($event->author, $event->message)->locale($member->locale ?? app()->getLocale()));
        }
    }
}
