<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\Events\GroupMessagePosted;
use App\Models\GroupMessage;
use App\Models\Member;

/** Whose message a new one replies to, or null: it replies to none, to the author's own, or to one that names nobody any more. */
final class RepliedToMember
{
    /** A member the message also names is left to the mention. */
    public function __invoke(GroupMessagePosted $event): ?Member
    {
        if ($event->message->in_reply_to_id === null) {
            return null;
        }

        $id = GroupMessage::query()->whereKey($event->message->in_reply_to_id)->value('member_id');

        return $id === null || (int) $id === (int) $event->author->getKey() || in_array((int) $id, $event->mentionedMemberIds, true)
            ? null
            : Member::find($id);
    }
}
