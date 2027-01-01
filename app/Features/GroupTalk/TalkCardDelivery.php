<?php

declare(strict_types=1);

namespace App\Features\GroupTalk;

use App\Features\Post\PostLock;
use App\Models\GroupMessage;
use App\Models\LinkCard;
use Illuminate\Support\Facades\DB;

/**
 * Attaching or filling a card moves nothing the poll reads forward from, so the message is reported as
 * changed, as a reaction on it is (docs/internals/link-cards.md, "The conversation page is talk's detail page").
 */
final class TalkCardDelivery
{
    /** The newest messages holding one URL that are re-sent when its card fills in; each takes its group's lock. */
    public const MAX_MESSAGES = 50;

    /** Call after the card has filled in, so a message attached meanwhile is either found here or sees the filled card itself. */
    public static function filled(LinkCard $card): void
    {
        GroupMessage::query()
            ->where('link_card_id', $card->getKey())
            ->orderByDesc('id')
            ->limit(self::MAX_MESSAGES)
            ->get(['id', 'group_id'])
            ->each(self::attached(...));
    }

    public static function attached(GroupMessage $message): void
    {
        DB::transaction(function () use ($message): void {
            if (PostLock::hold($message)) {
                TalkReactionVersion::bump($message);
            }
        }, attempts: 3);
    }
}
