<?php

namespace App\Features\Timeline\Queries;

use App\Features\Block\BlockLookup;
use App\Features\Timeline\TimelineFeedScope;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use App\Support\Stream\StreamQuery;
use App\Support\Stream\StreamWindow;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The viewer's own posts plus their friends' — top-level, newest first — matching OpenPNE 3's
 * friend-scoped timeline. The narrower cut of HomeFeed: it drops the all-members tier, so a
 * non-friend's members-only post never surfaces.
 */
class FriendFeed
{
    /** How late a post may commit after the time it carries and still reach a poll; a later one shows on a reload. */
    private const LATE_COMMIT_SECONDS = 60;

    public function __construct(
        private readonly int $manyFriends = Member::MANY_FRIENDS,
        private readonly int $window = 5_000,
    ) {}

    /**
     * Where a poll may start reading without missing a post: a friend's posts are spread across the site,
     * so polling from the newest row would read everything posted since it.
     */
    public static function pollFloor(): StreamCursor
    {
        return new StreamCursor(CarbonImmutable::now()->subSeconds(self::LATE_COMMIT_SECONDS)->startOfSecond(), 0);
    }

    /**
     * Where a list first drawn as $page starts its poll. A full one starts no earlier
     * than its oldest row, so neither the posts it left out nor a late one below that row arrive.
     *
     * @param  StreamPage<TimelinePost>  $page
     * @param  StreamCursor  $floor  pollFloor() taken before the page was read, so a post committed meanwhile is polled for
     */
    public static function pollStart(StreamPage $page, int $perPage, StreamCursor $floor): StreamCursor
    {
        return $page->rows->count() === $perPage ? StreamCursor::of($page->rows->last())->max($floor) : $floor;
    }

    /**
     * A page of the feed, named author by author as take() is.
     *
     * @return StreamPage<TimelinePost>
     */
    public function __invoke(Member $viewer, ?StreamCursor $before = null, int $perPage = RowsPage::DEFAULT): StreamPage
    {
        // A cursor of the other key type reads as no cursor, as StreamQuery::older() reads one.
        $older = $before === null || ! is_int($before->id) ? null : fn (QueryBuilder $posts) => $posts
            ->where('timeline_posts.created_at', '<=', $before->at)
            ->where(fn (QueryBuilder $q) => $q
                ->where('timeline_posts.created_at', '<', $before->at)
                ->orWhere('timeline_posts.id', '<', $before->id));
        $ids = $this->newestIds($viewer, $perPage + 1, $older);
        $rows = $this->named($viewer, array_slice($ids, 0, $perPage));

        return new StreamPage($rows, count($ids) > $perPage && $rows->isNotEmpty());
    }

    /** How many posts lie after $after, counted up to $cap: read author by author, or it would read everything posted on the site since. */
    public function countNewer(Member $viewer, StreamCursor $after, int $cap): int
    {
        return count($this->newestIds($viewer, $cap, newer: fn (QueryBuilder $posts) => $posts
            ->where('timeline_posts.created_at', '>=', $after->at)
            ->where(fn (QueryBuilder $q) => $q
                ->where('timeline_posts.created_at', '>', $after->at)
                ->orWhere('timeline_posts.id', '>', $after->id))));
    }

    /** @return EloquentCollection<int, TimelinePost> */
    public function newer(Member $viewer, StreamCursor $after, int $limit = RowsPage::MAX): EloquentCollection
    {
        return StreamQuery::newer($this->query($viewer), $after, $limit);
    }

    /**
     * First $limit posts, unpaginated — for the home gadgets, which must not read the host page's `?before=`.
     *
     * The posts are named author by author first: read along the site's time axis, a member whose
     * friends are quiet walks every post on it (docs/internals/timeline.md, "It is read
     * by author"). The audience is still visible()'s, asked in the statement that returns the bodies, so
     * a friendship ended or a post hidden in between only shortens the list.
     *
     * @return EloquentCollection<int, TimelinePost>
     */
    public function take(Member $viewer, int $limit): EloquentCollection
    {
        return $this->named($viewer, $this->newestIds($viewer, $limit));
    }

    /**
     * @param  list<int>  $ids  newest first
     * @return EloquentCollection<int, TimelinePost>
     */
    private function named(Member $viewer, array $ids): EloquentCollection
    {
        if ($ids === []) {
            return new EloquentCollection;
        }

        // Ordered here and not filtered on the reply flag, which never changes: given either, SQLite
        // reads the time axis whole instead of these keys.
        $position = array_flip($ids);

        return $this->visible($viewer)->whereKey($ids)->get()
            ->sortBy(fn (TimelinePost $post): int => $position[$post->getKey()])
            ->values();
    }

    /**
     * The friends whose newest post is among the $limit newest: any other friend has $limit posts
     * ahead of all of theirs.
     *
     * @param  (Closure(QueryBuilder): mixed)|null  $older  keeps the posts before a cursor
     * @return list<int>
     */
    private function newestAuthors(Member $viewer, int $limit, ?Closure $older): array
    {
        $friends = DB::table('friendships')
            ->where('friendships.member_id', $viewer->getKey())
            ->select('friendships.friend_id');
        BlockLookup::excludeOwnersBlockingViewer($friends, $viewer, 'friendships.friend_id');
        if ($older !== null) {
            return $this->newestAuthorsBefore($friends->pluck('friend_id')->map(fn (mixed $id): int => (int) $id)->all(), $limit, $older);
        }

        $newest = $this->friendPosts()
            ->select('timeline_posts.id')
            ->whereColumn('timeline_posts.member_id', 'friendships.friend_id')
            // Changes no row: without the leading column MySQL sorts all of a friend's posts
            // (docs/internals/ordering.md, "Correlated reads").
            ->orderByDesc('timeline_posts.member_id')
            ->orderByDesc('timeline_posts.created_at')
            ->orderByDesc('timeline_posts.id')
            ->limit(1);
        $friends->selectSub($newest, 'newest_id');

        return DB::query()
            ->fromSub($friends, 'friends')
            ->join('timeline_posts', 'timeline_posts.id', '=', 'friends.newest_id')
            ->orderByDesc('timeline_posts.created_at')
            ->orderByDesc('timeline_posts.id')
            ->limit($limit)
            ->pluck('friends.friend_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * newestAuthors() of the posts before a cursor. Each friend is named as a value: correlated, MySQL and
     * MariaDB read all their posts after the cursor first (docs/internals/ordering.md, "Correlated reads").
     *
     * @param  list<int>  $friendIds
     * @param  Closure(QueryBuilder): mixed  $older
     * @return list<int>
     */
    private function newestAuthorsBefore(array $friendIds, int $limit, Closure $older): array
    {
        $newest = [];
        // SQLite takes no more than 500 selects in one union.
        foreach (array_chunk($friendIds, 100) as $chunk) {
            $posts = null;
            foreach ($chunk as $friendId) {
                $one = $this->friendPosts()
                    ->where('member_id', $friendId)
                    ->tap($older)
                    ->select('member_id', 'created_at', 'id')
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(1);
                $posts = $posts === null ? DB::query()->fromSub($one, 'first') : $posts->unionAll($one);
            }
            array_push($newest, ...$posts->get()->all());
        }
        usort($newest, fn (object $a, object $b): int => [$b->created_at, (int) $b->id] <=> [$a->created_at, (int) $a->id]);

        return array_map(fn (object $post): int => (int) $post->member_id, array_slice($newest, 0, $limit));
    }

    /**
     * The $limit newest posts of the feed, among those $older and $newer keep.
     *
     * $newer is not asked while the authors are chosen: an author with a post after a cursor has their
     * newest one there too, and MySQL would read all the posts of each friend who has none.
     *
     * @param  (Closure(QueryBuilder): mixed)|null  $older
     * @param  (Closure(QueryBuilder): mixed)|null  $newer
     * @return list<int>
     */
    private function newestIds(Member $viewer, int $limit, ?Closure $older = null, ?Closure $newer = null): array
    {
        $recent = $viewer->hasAtLeastFriends($this->manyFriends) ? $this->newestIdsInWindow($viewer, $limit, $older, $newer) : null;
        if ($recent !== null) {
            return $recent;
        }

        $friendIds = $this->newestAuthors($viewer, $limit, $older);
        $newest = fn (QueryBuilder $posts, int $authorId): QueryBuilder => $posts
            ->where('member_id', $authorId)
            ->when($older !== null, $older)
            ->when($newer !== null, $newer)
            ->select('id', 'created_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit);

        $posts = $newest($this->topLevelPosts(), (int) $viewer->getKey());
        foreach ($friendIds as $friendId) {
            $posts->unionAll($newest($this->friendPosts(), $friendId));
        }

        return DB::query()
            ->fromSub($posts, 'newest')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * newestIds() read along the site's time axis, which a member with many friends soon fills a page
     * from, or null when the window ends before it answers.
     *
     * @param  (Closure(QueryBuilder): mixed)|null  $older
     * @param  (Closure(QueryBuilder): mixed)|null  $newer
     * @return list<int>|null
     */
    private function newestIdsInWindow(Member $viewer, int $limit, ?Closure $older, ?Closure $newer): ?array
    {
        // The index is named because MariaDB walks from the newest post down to the cursor without it.
        $axis = TimelinePost::query()
            ->forceIndex(TimelinePost::TIME_AXIS_INDEX)
            ->whereNull('in_reply_to_id')
            ->whereNotNull('timeline_posts.created_at')
            ->orderByDesc('timeline_posts.created_at')
            ->orderByDesc('timeline_posts.id');
        foreach (array_filter([$older, $newer]) as $keep) {
            $keep($axis->getQuery());
        }

        $edge = StreamWindow::edge($axis, $this->window);
        if ($edge !== null) {
            StreamWindow::from($axis, $edge);
        }
        TimelineFeedScope::applyFriendsOnly($axis, $viewer);
        $ids = $axis->limit($limit)->pluck('timeline_posts.id')->map(fn (mixed $id): int => (int) $id)->all();

        return $edge === null || count($ids) === $limit ? $ids : null;
    }

    private function topLevelPosts(): QueryBuilder
    {
        return DB::table('timeline_posts')->whereNull('in_reply_to_id');
    }

    private function friendPosts(): QueryBuilder
    {
        return $this->topLevelPosts()->where('visibility', '<=', Visibility::Friends->value);
    }

    /** @return Builder<TimelinePost> */
    private function query(Member $viewer): Builder
    {
        return $this->visible($viewer)->whereNull('in_reply_to_id')->orderByDesc('created_at')->orderByDesc('id');
    }

    /** @return Builder<TimelinePost> */
    private function visible(Member $viewer): Builder
    {
        $query = TimelinePost::query()
            ->with(['member.avatar.file', 'images.file', 'linkCard.image', 'mentions', 'tags'])
            ->withCount('replies');

        TimelineFeedScope::applyFriendsOnly($query, $viewer);

        return $query;
    }
}
