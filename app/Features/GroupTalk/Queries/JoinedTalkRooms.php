<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\TalkRoom;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use Carbon\CarbonImmutable;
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
            ->select('groups.*', 'group_members.is_talk_muted', 'group_members.talk_read_at', 'group_members.talk_read_message_id')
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
     * @param  Collection<int, Group>  $groups  rows of {@see ordered()}
     * @return array<int, int> keyed by group id; a room with nothing unread may be absent
     */
    public function unread(Member $viewer, Collection $groups): array
    {
        return ($this->counts)((int) $viewer->getKey(), $this->boundaries($groups));
    }

    /**
     * The read cursors of the rooms whose newest message lies after them; the others hold nothing
     * unread, and on most page views that is every room.
     *
     * @param  Collection<int, Group>  $groups
     * @return array<int, GroupTalkCursor>
     */
    private function boundaries(Collection $groups): array
    {
        $boundaries = [];
        foreach ($groups as $group) {
            $boundary = new GroupTalkCursor(CarbonImmutable::parse($group->talk_read_at), (int) $group->talk_read_message_id);
            if ($group->latest_message_at === null) {
                continue;
            }
            $latest = new GroupTalkCursor(CarbonImmutable::parse($group->latest_message_at), (int) $group->latest_message_id);
            if ([$latest->at, $latest->id] > [$boundary->at, $boundary->id]) {
                $boundaries[(int) $group->getKey()] = $boundary;
            }
        }

        return $boundaries;
    }

    /**
     * @param  Collection<int, Group>  $groups
     * @return Collection<int, TalkRoom>
     */
    private function rooms(Member $viewer, Collection $groups, bool $withUnreadMentions): Collection
    {
        $unread = $this->unread($viewer, $groups);
        $mentions = $withUnreadMentions
            ? $this->counts->mentions((int) $viewer->getKey(), $this->boundaries($groups))
            : null;

        // The ordering already named the exact rows, so the bodies are one lookup by primary key
        // rather than a "newest message" query per room.
        $ids = $groups->pluck('latest_message_id')->filter()->values()->all();
        $messages = $ids === []
            ? new Collection
            : GroupMessage::query()->whereIn('id', $ids)->with('author')->withExists(['pictures', 'images'])->get()->keyBy('id');

        return $groups->map(fn (Group $group): TalkRoom => new TalkRoom(
            group: $group,
            unread: $unread[$group->getKey()] ?? 0,
            muted: (bool) $group->is_talk_muted,
            latest: $messages->get($group->latest_message_id),
            unreadMentions: $mentions === null ? null : ($mentions[$group->getKey()] ?? 0),
        ));
    }
}
