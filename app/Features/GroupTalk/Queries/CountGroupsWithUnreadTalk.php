<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\UnreadTalkScope;
use App\Models\Member;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/**
 * A group has unread talk when its newest message by someone else lies after the cursor, so one row a
 * group answers. An EXISTS over the unread would read a caught-up group whole to find none.
 */
class CountGroupsWithUnreadTalk
{
    public function __invoke(Member $viewer): int
    {
        $viewerId = (int) $viewer->getKey();

        return DB::table('group_members')
            ->where('member_id', $viewerId)
            ->where(fn (Builder $level) => TalkNotifyLevelScope::notQuiet($level))
            // The newest by anyone settles a caught-up group from the index alone, which the second
            // cannot: it reads the row for its author. A group without such a message compares
            // against NULL and is left out.
            ->where($this->cursor(), '<', $this->newest())
            ->where($this->cursor(), '<', $this->newest()->tap(fn (Builder $messages) => UnreadTalkScope::byOthers($messages, $viewerId)))
            ->count();
    }

    /** @return Expression<string> */
    private function cursor(): Expression
    {
        return DB::raw('(talk_read_at, talk_read_message_id)');
    }

    private function newest(): Builder
    {
        return NewestTalkMessage::of('group_members.group_id', ['group_messages.created_at', 'group_messages.id']);
    }
}
