<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Models\Group;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A snapshot of the boundary at render time: mark-read fires seconds later, and a divider that
 * followed the live cursor would race away from the reader. A non-member holds no membership row and
 * so no boundary: null, not zero.
 */
class TalkUnreadSnapshot
{
    public function __construct(private readonly UnreadTalkCounts $counts) {}

    /** @return array{count: int, at: CarbonImmutable, id: int}|null */
    public function __invoke(Group $group, Member $viewer): ?array
    {
        $groupId = (int) $group->getKey();
        $viewerId = (int) $viewer->getKey();

        $row = DB::table('group_members')
            ->where('group_id', $groupId)
            ->where('member_id', $viewerId)
            ->select('talk_read_at', 'talk_read_message_id')
            ->first();

        if ($row === null) {
            return null;
        }

        $boundary = new GroupTalkCursor(CarbonImmutable::parse($row->talk_read_at), (int) $row->talk_read_message_id);

        return [
            'count' => ($this->counts)($viewerId, [$groupId => $boundary])[$groupId],
            'at' => $boundary->at,
            'id' => $boundary->id,
        ];
    }
}
