<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\GroupTalkPage;
use App\Models\Group;
use App\Models\GroupMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Keyset by `(created_at, id)`, never offset: a chat is written to while it is being read, so an
 * offset page would shift under the reader. The comparison is written out rather than as a row
 * constructor (docs/internals/ordering.md, "Keyset and offset").
 */
class GroupTalkMessages
{
    /** The page size in both directions, and never client-controlled. */
    public const PER_PAGE = 50;

    /**
     * Shared with {@see TouchedGroupMessages}: a touched row replaces the client's whole row, so the
     * two have to serialize to the same shape.
     *
     * @var list<string>
     */
    public const WITH = ['author.avatar.file', 'mentions', 'images.file', 'linkCard.image', 'pictureSticker.file', 'calendarEntry:id,group_message_id,title,start_date,repeats,repeats_until,skipped_days', 'todo:id,group_message_id,title,done_at', 'keptTopics:id,talk_to_id,name'];

    public const CONTEXT = 10;

    public function latest(Group $group, int $limit = self::PER_PAGE): GroupTalkPage
    {
        return $this->backwardsFrom($group, null, $limit);
    }

    public function before(Group $group, GroupTalkCursor $cursor, int $limit = self::PER_PAGE): GroupTalkPage
    {
        return $this->backwardsFrom($group, $cursor, $limit);
    }

    /** The page that ends at $cursor, the row at it included: a newest-first screen opens an anchor at its top. */
    public function upTo(Group $group, GroupTalkCursor $cursor, int $limit = self::PER_PAGE): GroupTalkPage
    {
        $page = $this->backwardsFrom($group, $cursor, $limit, inclusive: true);

        return new GroupTalkPage($page->messages, $page->hasOlder, hasNewer: $this->newerThan($group, $cursor)->exists());
    }

    /**
     * Those of the named messages that are still there, as they read now.
     *
     * @param  list<int>  $ids
     */
    public function only(Group $group, array $ids): GroupTalkPage
    {
        $rows = GroupMessage::query()->where('group_id', $group->getKey())->with(self::WITH)->whereKey(array_slice($ids, 0, self::PER_PAGE))->orderBy('created_at')->orderBy('id')->get();

        return new GroupTalkPage($rows->toBase(), hasOlder: false, hasNewer: false);
    }

    public function after(Group $group, GroupTalkCursor $cursor): GroupTalkPage
    {
        $rows = $this->forwardFrom($group, $cursor);

        // Older rows are by definition already held by whoever is polling.
        return new GroupTalkPage(
            $rows->take(self::PER_PAGE)->values(),
            hasOlder: false,
            hasNewer: $rows->count() > self::PER_PAGE,
        );
    }

    /**
     * One contiguous slice, so the client can replace its list with it: a list assembled from two
     * stretches would draw the hole between them as conversation.
     */
    public function around(Group $group, GroupTalkCursor $cursor): GroupTalkPage
    {
        $read = $this->beyond($this->query($group), $cursor, '<=')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::CONTEXT + 1)
            ->get();

        $unread = $this->forwardFrom($group, $cursor);

        return new GroupTalkPage(
            $read->take(self::CONTEXT)->reverse()->values()->concat($unread->take(self::PER_PAGE))->values(),
            hasOlder: $read->count() > self::CONTEXT,
            hasNewer: $unread->count() > self::PER_PAGE,
        );
    }

    /**
     * Where the talk opens for a day: at the first message of it, or else at the next one after it, or at the
     * newest where nothing was said since. Null in a talk without a message.
     *
     * @param  string  $day  Y-m-d on the site's clock
     */
    public function firstFrom(Group $group, string $day): ?GroupMessage
    {
        return $this->query($group)->where('created_at', '>=', Carbon::parse($day)->startOfDay())->orderBy('created_at')->orderBy('id')->first()
            ?? $this->query($group)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    /**
     * Rows strictly after $cursor, oldest first, one over the cap so the caller can tell a full page
     * from an exhausted one.
     *
     * @return Collection<int, GroupMessage>
     */
    private function forwardFrom(Group $group, GroupTalkCursor $cursor): Collection
    {
        return $this->newerThan($group, $cursor)
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::PER_PAGE + 1)
            ->get();
    }

    /** @return Builder<GroupMessage> */
    private function newerThan(Group $group, GroupTalkCursor $cursor): Builder
    {
        return $this->beyond($this->query($group), $cursor, '>');
    }

    /**
     * @param  Builder<GroupMessage>  $query
     * @param  '<'|'<='|'>'  $side  how the rows lie to the cursor
     * @return Builder<GroupMessage>
     */
    private function beyond(Builder $query, GroupTalkCursor $cursor, string $side): Builder
    {
        // The first bound adds no condition; it is the one an index range starts from.
        return $query->where('created_at', $side === '>' ? '>=' : '<=', $cursor->at)
            ->where(fn (Builder $within) => $within
                ->where('created_at', $side === '>' ? '>' : '<', $cursor->at)
                ->orWhere('id', $side, $cursor->id));
    }

    private function backwardsFrom(Group $group, ?GroupTalkCursor $cursor, int $limit, bool $inclusive = false): GroupTalkPage
    {
        $query = $this->query($group);

        if ($cursor !== null) {
            $this->beyond($query, $cursor, $inclusive ? '<=' : '<');
        }

        $rows = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();

        $hasOlder = $rows->count() > $limit;

        return new GroupTalkPage($rows->take($limit)->reverse()->values(), $hasOlder);
    }

    /**
     * The index is named because MySQL and MariaDB, given only the group, read every message between the newest
     * and the cursor (docs/internals/ordering.md, "The index of a deep page").
     *
     * @return Builder<GroupMessage>
     */
    private function query(Group $group): Builder
    {
        return GroupMessage::query()
            ->forceIndex(GroupMessage::TIME_AXIS_INDEX)
            ->where('group_id', $group->getKey())
            ->with(self::WITH);
    }
}
