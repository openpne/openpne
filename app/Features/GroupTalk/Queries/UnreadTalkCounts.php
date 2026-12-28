<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\UnreadTalkScope;
use App\Models\GroupMessage;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One statement for all the given rooms, so a room never has more unread mentions than unread messages. */
class UnreadTalkCounts
{
    /** Enough for a pill, which says 99+ from here on: a member long away has every message since to count, on every page. */
    public const FOR_A_PILL = 100;

    /**
     * @param  array<int, array{at: string, id: int}>  $boundaries  the viewer's read cursors as stored, keyed by group id
     * @param  int|null  $upTo  a count stops here, so that is "this many or more"; null counts them all
     * @return array<int, array{count: int, mentions: int|null}> keyed by group id; `mentions` is how many of the
     *                                                           unread address the viewer, by a mention or a reply, or null when not asked
     */
    public function __invoke(int $viewerId, array $boundaries, bool $withMentions = false, ?int $upTo = null): array
    {
        if ($boundaries === []) {
            return [];
        }

        $query = DB::query();
        foreach ($boundaries as $groupId => ['at' => $at, 'id' => $id]) {
            $unread = fn (): EloquentBuilder => UnreadTalkScope::since(
                GroupMessage::query()->forceIndex(GroupMessage::TIME_AXIS_INDEX)->where('group_messages.group_id', $groupId),
                $at,
                $id,
                $viewerId,
            );
            $query->selectSub($this->count($unread(), $upTo), "unread_{$groupId}");
            if ($withMentions) {
                $query->selectSub($this->count($this->addressing($unread(), $viewerId), $upTo), "mentions_{$groupId}");
            }
        }
        $row = (array) $query->first();

        $counts = [];
        foreach (array_keys($boundaries) as $groupId) {
            $counts[$groupId] = [
                'count' => (int) $row["unread_{$groupId}"],
                'mentions' => $withMentions ? (int) $row["mentions_{$groupId}"] : null,
            ];
        }

        return $counts;
    }

    /** @param  EloquentBuilder<GroupMessage>  $messages */
    private function count(EloquentBuilder $messages, ?int $upTo): Builder
    {
        return $upTo === null
            ? $messages->toBase()->selectRaw('count(*)')
            : DB::query()->fromSub($messages->toBase()->selectRaw('1')->limit($upTo), 'counted')->selectRaw('count(*)');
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
