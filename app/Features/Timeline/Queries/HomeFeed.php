<?php

namespace App\Features\Timeline\Queries;

use App\Features\Post\PostScope;
use App\Features\Timeline\Serializers\TimelinePostSerializer;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use App\Support\Stream\StreamQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The cross-member home feed, newest first. Replies are excluded, matching OpenPNE 3's timeline,
 * which lists top-level activities.
 */
class HomeFeed
{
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

    public function countNewer(Member $viewer, StreamCursor $after, int $cap): int
    {
        return StreamQuery::countNewer($this->query($viewer), $after, $cap);
    }

    /**
     * First $limit posts, unpaginated — for the home dashboard digest, which must not read the host page's `?before=`.
     * Loads only what {@see TimelinePostSerializer::summary()} reads.
     *
     * @return Collection<int, TimelinePost>
     */
    public function summaries(Member $viewer, int $limit): Collection
    {
        return $this->query($viewer)->setEagerLoads([])->with('member.avatar.file')->limit($limit)->get();
    }

    /** @return Builder<TimelinePost> */
    private function query(Member $viewer): Builder
    {
        $query = TimelinePost::query()
            ->forceIndex(TimelinePost::TIME_AXIS_INDEX)
            ->whereNull('in_reply_to_id')
            ->with(['member.avatar.file', 'images.file', 'linkCard.image', 'mentions', 'tags'])
            ->withCount('replies');

        PostScope::readable($query, $viewer, Feature::Friend->enabled());

        return $query->orderByDesc('created_at')->orderByDesc('id');
    }
}
