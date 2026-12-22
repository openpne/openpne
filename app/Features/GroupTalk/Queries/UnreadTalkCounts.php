<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\UnreadTalkScope;
use App\Models\GroupMessage;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One statement for all the given rooms, each counted from its own boundary. */
class UnreadTalkCounts
{
    /**
     * @param  array<int, GroupTalkCursor>  $boundaries  the viewer's read cursors, keyed by group id
     * @return array<int, int> keyed by group id
     */
    public function __invoke(int $viewerId, array $boundaries): array
    {
        return $this->count($boundaries, fn (int $groupId, GroupTalkCursor $boundary): EloquentBuilder => $this->unread($viewerId, $groupId, $boundary));
    }

    /**
     * How many of the unread address the viewer, by a mention or by a reply to them.
     *
     * @param  array<int, GroupTalkCursor>  $boundaries  the viewer's read cursors, keyed by group id
     * @return array<int, int> keyed by group id
     */
    public function mentions(int $viewerId, array $boundaries): array
    {
        return $this->count($boundaries, fn (int $groupId, GroupTalkCursor $boundary): EloquentBuilder => $this->addressing(
            $this->unread($viewerId, $groupId, $boundary),
            $viewerId,
        ));
    }

    /**
     * @param  array<int, GroupTalkCursor>  $boundaries
     * @param  callable(int, GroupTalkCursor): EloquentBuilder<GroupMessage>  $messages
     * @return array<int, int>
     */
    private function count(array $boundaries, callable $messages): array
    {
        if ($boundaries === []) {
            return [];
        }

        $query = DB::query();
        foreach ($boundaries as $groupId => $boundary) {
            $query->selectSub($messages($groupId, $boundary)->selectRaw('count(*)'), "room_{$groupId}");
        }
        $row = (array) $query->first();

        $counts = [];
        foreach (array_keys($boundaries) as $groupId) {
            $counts[$groupId] = (int) $row["room_{$groupId}"];
        }

        return $counts;
    }

    /** @return EloquentBuilder<GroupMessage> */
    private function unread(int $viewerId, int $groupId, GroupTalkCursor $boundary): EloquentBuilder
    {
        return UnreadTalkScope::since(
            GroupMessage::query()->where('group_messages.group_id', $groupId),
            $boundary,
            $viewerId,
        );
    }

    /**
     * A semi-join rather than a join, and one OR rather than two counts, so a message that both names
     * the viewer and answers them is one unread message. On SQLite the mentions arm needs the composite
     * `(member_id, group_message_id)` index, a `member_id`-only one scanning every mention of the viewer
     * (docs/internals/ordering.md, "SQLite foreign-key indexes").
     *
     * @param  EloquentBuilder<GroupMessage>  $messages
     * @return EloquentBuilder<GroupMessage>
     */
    private function addressing(EloquentBuilder $messages, int $viewerId): EloquentBuilder
    {
        return $messages->where(fn (EloquentBuilder $addressed) => $addressed
            ->whereExists(fn (Builder $named) => $named
                ->from('group_message_mentions')
                ->whereColumn('group_message_mentions.group_message_id', 'group_messages.id')
                ->where('group_message_mentions.member_id', $viewerId))
            // The parent is matched on its group as well as its id: `in_reply_to_id` carries
            // no foreign key, so a row that is gone leaves the id behind and only a live
            // message of this room may answer for it.
            ->orWhereExists(fn (Builder $answered) => $answered
                ->from('group_messages as parents')
                ->whereColumn('parents.id', 'group_messages.in_reply_to_id')
                ->whereColumn('parents.group_id', 'group_messages.group_id')
                ->where('parents.member_id', $viewerId)));
    }
}
