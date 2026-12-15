<?php

namespace App\Features\Timeline\Queries;

use App\Features\Timeline\TimelineFeedScope;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use App\Support\Stream\StreamQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The viewer's own posts plus their friends' — top-level, newest first — matching OpenPNE 3's
 * friend-scoped timeline. The narrower cut of HomeFeed: it drops the all-members tier, so a
 * non-friend's members-only post never surfaces.
 */
class FriendFeed
{
    /** A post's time is taken before its image is stored and its transaction commits, which imgproxy's 20-second timeout bounds. */
    private const LATE_COMMIT_SECONDS = 60;

    /**
     * Where a poll may start reading without missing a post: a friend's posts are spread across the site,
     * so polling from the newest row would read everything posted since it.
     */
    public static function pollFloor(): StreamCursor
    {
        return new StreamCursor(CarbonImmutable::now()->subSeconds(self::LATE_COMMIT_SECONDS)->startOfSecond(), 0);
    }

    /** @return StreamPage<TimelinePost> */
    public function __invoke(Member $viewer, ?StreamCursor $before = null, int $perPage = RowsPage::DEFAULT): StreamPage
    {
        return StreamQuery::older($this->query($viewer), $before, $perPage);
    }

    /** @return EloquentCollection<int, TimelinePost> */
    public function newer(Member $viewer, StreamCursor $after, int $limit = RowsPage::MAX): EloquentCollection
    {
        return StreamQuery::newer($this->query($viewer), $after, $limit);
    }

    /**
     * First $limit posts, unpaginated — for the home timeline gadget, which must not read the host page's `?before=`.
     *
     * @return Collection<int, TimelinePost>
     */
    public function take(Member $viewer, int $limit): Collection
    {
        return $this->query($viewer)->limit($limit)->get();
    }

    /** @return Builder<TimelinePost> */
    private function query(Member $viewer): Builder
    {
        $query = TimelinePost::query()
            ->whereNull('in_reply_to_id')
            ->with(['member.avatar.file', 'images.file', 'linkCard.image', 'mentions', 'tags'])
            ->withCount('replies');

        TimelineFeedScope::applyFriendsOnly($query, $viewer);

        return $query->orderByDesc('created_at')->orderByDesc('id');
    }
}
