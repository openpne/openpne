<?php

namespace App\Features\DirectMessage\Queries;

use App\Features\DirectMessage\DirectMessageComposeData;
use App\Features\Stickers\StickerLook;
use App\Models\DirectMessageRecipient;
use App\Models\Member;
use App\Models\Sticker;

/**
 * The Classic inbox reads its replied mark off `parent_id`, so a chat send answers the top row of the
 * viewer's inbox from that member, read rows only so an unopened row never shows as replied.
 */
class ChatReplyLineage
{
    public function __invoke(Member $viewer, Member $counterpart, string $body, StickerLook|Sticker|null $sticker = null): DirectMessageComposeData
    {
        $answered = DirectMessageRecipient::query()
            ->ofDelivered()
            ->recipientLive()
            ->join('direct_messages', 'direct_messages.id', '=', 'direct_message_recipients.direct_message_id')
            ->where('direct_message_recipients.recipient_id', $viewer->getKey())
            ->whereNotNull('direct_message_recipients.read_at')
            ->where('direct_messages.sender_id', $counterpart->getKey())
            ->orderByDesc('direct_message_recipients.created_at')
            ->orderByDesc('direct_message_recipients.id')
            ->first(['direct_messages.id', 'direct_messages.thread_id']);

        return new DirectMessageComposeData(
            (int) $counterpart->getKey(),
            subject: null,
            body: $body,
            parentId: $answered === null ? null : (int) $answered->id,
            threadId: $answered === null ? null : (int) ($answered->thread_id ?? $answered->id),
            sticker: $sticker,
        );
    }
}
