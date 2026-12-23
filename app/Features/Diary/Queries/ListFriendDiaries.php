<?php

namespace App\Features\Diary\Queries;

use App\Features\Block\BlockLookup;
use App\Models\Diary;
use App\Models\Member;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use App\Support\Stream\StreamQuery;
use App\Support\Stream\StreamWindow;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Diaries by the viewer's friends, newest first: the threshold is Friends, so a friend's Private
 * entries stay out and no friends at all yields an empty feed. Owners blocking the viewer are
 * excluded for the friend who has since blocked them.
 */
class ListFriendDiaries
{
    public const PER_PAGE = 20;

    public function __construct(
        private readonly int $manyFriends = Member::MANY_FRIENDS,
        private readonly int $window = 5_000,
    ) {}

    /** @return StreamPage<Diary> */
    public function __invoke(Member $viewer, ?StreamCursor $before = null, int $perPage = self::PER_PAGE): StreamPage
    {
        $friendIds = $this->friendIds($viewer);

        return $this->pageInWindow($viewer, $friendIds, $before, $perPage)
            ?? StreamQuery::older($this->query($viewer, $friendIds), $before, $perPage);
    }

    /**
     * First $limit diaries, unpaginated.
     *
     * @return Collection<int, Diary>
     */
    public function take(Member $viewer, int $limit): Collection
    {
        $friendIds = $this->friendIds($viewer);

        return $this->pageInWindow($viewer, $friendIds, null, $limit)->rows
            ?? $this->query($viewer, $friendIds)->limit($limit)->get();
    }

    /**
     * The page read along the site's time axis, which a member with many friends soon fills, or null for
     * a member with few and when the window ends first. Asked by author, every diary of those friends is
     * read and sorted.
     *
     * @param  list<int>  $friendIds
     * @return StreamPage<Diary>|null
     */
    private function pageInWindow(Member $viewer, array $friendIds, ?StreamCursor $before, int $perPage): ?StreamPage
    {
        if (count($friendIds) < $this->manyFriends) {
            return null;
        }

        $axis = Diary::query()
            ->forceIndex('diaries_created_at_id_index')
            ->when($before !== null && is_int($before->id), fn (Builder $q) => $q
                ->where('created_at', '<=', $before->at)
                ->where(fn (Builder $q) => $q->where('created_at', '<', $before->at)->orWhere('id', '<', $before->id)))
            ->whereNotNull('created_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        $edge = StreamWindow::edge($axis, $this->window);

        $query = $this->query($viewer, $friendIds)->forceIndex('diaries_created_at_id_index');
        if ($edge !== null) {
            StreamWindow::from($query, $edge);
        }
        $page = StreamQuery::older($query, $before, $perPage);

        return $edge === null || $page->hasOlder ? $page : null;
    }

    /** @return list<int> */
    private function friendIds(Member $viewer): array
    {
        return $viewer->friendships()->pluck('members.id')->all();
    }

    /**
     * @param  list<int>  $friendIds
     * @return Builder<Diary>
     */
    private function query(Member $viewer, array $friendIds): Builder
    {
        $query = Diary::with('member.avatar.file')->withCount(['comments', 'pictures'])
            ->whereIntegerInRaw('member_id', $friendIds)
            ->where('visibility', '<=', Visibility::Friends->value);

        BlockLookup::excludeOwnersBlockingViewer($query, $viewer, 'diaries.member_id');

        return $query->orderByDesc('created_at')->orderByDesc('id');
    }
}
