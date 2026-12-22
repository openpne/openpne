<?php

namespace App\Features\Timeline\Queries;

use App\Features\Block\BlockLookup;
use App\Features\Timeline\TimelineFeedScope;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamQuery;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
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

    /**
     * Where a poll may start reading without missing a post: a friend's posts are spread across the site,
     * so polling from the newest row would read everything posted since it.
     */
    public static function pollFloor(): StreamCursor
    {
        return new StreamCursor(CarbonImmutable::now()->subSeconds(self::LATE_COMMIT_SECONDS)->startOfSecond(), 0);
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
     * friends are quiet walks every post on it (docs/internals/timeline.md, "The friend feed is read
     * by author"). The audience is still visible()'s, asked in the statement that returns the bodies, so
     * a friendship ended or a post hidden in between only shortens the list.
     *
     * @return EloquentCollection<int, TimelinePost>
     */
    public function take(Member $viewer, int $limit): EloquentCollection
    {
        $ids = $this->newestIds($viewer, $this->newestAuthors($viewer, $limit), $limit);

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
     * @return list<int>
     */
    private function newestAuthors(Member $viewer, int $limit): array
    {
        $newest = $this->friendPosts()
            ->select('timeline_posts.id')
            ->whereColumn('timeline_posts.member_id', 'friendships.friend_id')
            // Changes no row: without the leading column MySQL sorts all of a friend's posts
            // (docs/internals/ordering.md, "Correlated reads").
            ->orderByDesc('timeline_posts.member_id')
            ->orderByDesc('timeline_posts.created_at')
            ->orderByDesc('timeline_posts.id')
            ->limit(1);

        $friends = DB::table('friendships')
            ->where('friendships.member_id', $viewer->getKey())
            ->select('friendships.friend_id')
            ->selectSub($newest, 'newest_id');
        BlockLookup::excludeOwnersBlockingViewer($friends, $viewer, 'friendships.friend_id');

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
     * @param  list<int>  $friendIds
     * @return list<int>
     */
    private function newestIds(Member $viewer, array $friendIds, int $limit): array
    {
        $newest = fn (QueryBuilder $posts, int $authorId): QueryBuilder => $posts
            ->where('member_id', $authorId)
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
