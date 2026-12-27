<?php

namespace App\Features\DirectMessage\Actions;

use App\Features\DirectMessage\ConversationCursor;
use App\Features\DirectMessage\ConversationScope;
use App\Features\DirectMessage\Exceptions\DirectMessageActionException;
use App\Features\DirectMessage\Exceptions\DirectMessageActionFailure;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;

/**
 * See `docs/internals/direct-messages.md`, "Mark-read".
 *
 * @throws DirectMessageActionException
 */
class MarkConversationRead
{
    /**
     * @param  Member|null  $counterpart  null = the withdrawn bucket
     * @return int receipts marked read
     */
    public function __invoke(Member $viewer, ?Member $counterpart, int $messageId): int
    {
        $foot = ConversationScope::apply(DirectMessage::query(), $viewer, $counterpart)
            ->find($messageId, ['id', 'created_at']);

        if ($foot === null) {
            throw new DirectMessageActionException(DirectMessageActionFailure::UnknownMessage);
        }

        $foot = ConversationCursor::of($foot);

        return DirectMessageRecipient::query()
            ->where('recipient_id', $viewer->getKey())
            ->whereNull('read_at')
            // A trashed receipt is not on the chat screen to be read, and restoring it from the
            // mailbox should hand back a message that has never been opened.
            ->recipientLive()
            ->whereHas('directMessage', function (Builder $message) use ($counterpart, $foot): void {
                ConversationScope::inbound($message, $counterpart);
                $foot->upTo($message);
            })
            ->update(['read_at' => now()]);
    }
}
