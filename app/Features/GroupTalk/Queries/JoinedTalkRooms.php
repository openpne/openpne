<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\TalkNotifyLevel;
use App\Features\GroupTalk\TalkRoom;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Support\Collection;

/**
 * The order is decided in SQL before the page is cut: paging the groups first and then reading their
 * newest messages sorts the page rather than the membership. The newest tuple rides along as two
 * correlated subselects because a subselect in the select list returns one column, and SQLite has no
 * lateral join.
 */
class JoinedTalkRooms
{
    public const PER_PAGE = 20;

    public function __construct(private readonly UnreadTalkCounts $counts) {}

    /**
     * A caller with no request behind it must name $page, since `paginate()` otherwise answers page
     * one every time.
     *
     * @return LengthAwarePaginator<int, TalkRoom>
     */
    public function __invoke(Member $viewer, int $perPage = self::PER_PAGE, ?int $page = null, bool $withUnreadMentions = false): LengthAwarePaginator
    {
        $paginator = $this->ordered($viewer)->paginate($perPage, page: $page);

        return $paginator->setCollection($this->rooms($viewer, $paginator->getCollection(), $withUnreadMentions));
    }

    /**
     * No unread count rides along: MySQL evaluates a projection for every joined room before it cuts
     * the page, so {@see unread()} counts the rooms that are kept.
     *
     * @return EloquentBuilder<Group>
     */
    public function ordered(Member $viewer): EloquentBuilder
    {
        return Group::query()
            ->join('group_members', 'group_members.group_id', '=', 'groups.id')
            ->where('group_members.member_id', $viewer->getKey())
            ->select('groups.*', 'group_members.talk_notify_level', 'group_members.talk_read_at', 'group_members.talk_read_message_id')
            ->addSelect([
                'latest_message_at' => NewestTalkMessage::of('groups.id', 'group_messages.created_at'),
                'latest_message_id' => NewestTalkMessage::of('groups.id', 'group_messages.id'),
            ])
            ->with('image')
            // A CASE rather than a reliance on where the engine collates NULL in a descending sort,
            // which is not a portable answer.
            ->orderByRaw('case when latest_message_at is null then 1 else 0 end')
            ->orderByDesc('latest_message_at')
            ->orderByDesc('latest_message_id')
            ->orderByDesc('group_members.created_at')
            ->orderByDesc('groups.id');
    }

    /**
     * Counts only the rooms whose newest message lies after the read cursor; the others hold nothing
     * unread, and on most page views that is every room.
     *
     * With the mentions the counts are whole, for an AI to read; without, they are for a pill.
     *
     * @param  Collection<int, Group>  $groups  rows of {@see ordered()}
     * @return array<int, array{count: int, mentions: int|null}> keyed by group id; a room with nothing unread may be absent
     */
    public function unread(Member $viewer, Collection $groups, bool $withMentions = false): array
    {
        $boundaries = [];
        foreach ($groups as $group) {
            $at = (string) $group->talk_read_at;
            $id = (int) $group->talk_read_message_id;
            if ($group->latest_message_at !== null && [(string) $group->latest_message_at, (int) $group->latest_message_id] > [$at, $id]) {
                $boundaries[(int) $group->getKey()] = ['at' => $at, 'id' => $id];
            }
        }

        return ($this->counts)((int) $viewer->getKey(), $boundaries, $withMentions, $withMentions ? null : UnreadTalkCounts::FOR_A_PILL);
    }

    /**
     * @param  Collection<int, Group>  $groups
     * @return Collection<int, TalkRoom>
     */
    private function rooms(Member $viewer, Collection $groups, bool $withUnreadMentions): Collection
    {
        $unread = $this->unread($viewer, $groups, $withUnreadMentions);

        // The ordering already named the exact rows, so the bodies are one lookup by primary key
        // rather than a "newest message" query per room.
        $ids = $groups->pluck('latest_message_id')->filter()->values()->all();
        $messages = $ids === []
            ? new Collection
            : GroupMessage::query()->whereIn('id', $ids)->with('author')->withExists(['pictures', 'images'])->get()->keyBy('id');

        return $groups->map(fn (Group $group): TalkRoom => new TalkRoom(
            group: $group,
            unread: $unread[$group->getKey()]['count'] ?? 0,
            muted: (bool) TalkNotifyLevel::tryFrom((string) $group->talk_notify_level)?->isQuiet(),
            latest: $messages->get($group->latest_message_id),
            unreadMentions: $withUnreadMentions ? ($unread[$group->getKey()]['mentions'] ?? 0) : null,
        ));
    }
}
