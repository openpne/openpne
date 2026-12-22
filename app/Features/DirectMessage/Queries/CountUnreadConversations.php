<?php

namespace App\Features\DirectMessage\Queries;

use App\Models\Member;
use Illuminate\Support\Facades\DB;

/** See `docs/internals/direct-messages.md`, "Two counts, two questions". */
class CountUnreadConversations
{
    public function __invoke(Member $viewer): int
    {
        // Joined from the viewer's receipts: SQLite walks every message on the site for an EXISTS over
        // them. A message with two receipts joins twice, which neither aggregate below notices.
        $row = DB::table('direct_message_recipients as delivery')
            ->join('direct_messages as conversation', 'conversation.id', '=', 'delivery.direct_message_id')
            ->where('delivery.recipient_id', $viewer->getKey())
            ->whereNull('delivery.read_at')
            ->whereNull('delivery.recipient_deleted_at')
            ->whereNull('delivery.recipient_purged_at')
            ->where('conversation.is_draft', false)
            // COUNT(DISTINCT) skips the null sender, so the second column adds the withdrawn bucket
            // back as the single conversation it is read as.
            ->selectRaw('count(distinct conversation.sender_id) as named')
            // MAX over no rows is null, which is the zero this wants.
            ->selectRaw('max(case when conversation.sender_id is null then 1 else 0 end) as withdrawn')
            ->first();

        return (int) $row->named + (int) $row->withdrawn;
    }
}
