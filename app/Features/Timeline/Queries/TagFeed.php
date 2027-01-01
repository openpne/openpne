<?php

namespace App\Features\Timeline\Queries;

use App\Features\Post\PostScope;
use App\Features\Timeline\HashtagParser;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use App\Support\Stream\StreamQuery;
use App\Support\Stream\StreamWindow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * HomeFeed narrowed to the top-level posts carrying the tag: the audience is the home feed's,
 * unchanged, because a tag collects posts rather than widening who may read them. The term goes
 * through {@see HashtagParser::normalize} since the stored tag is normalized and the column is
 * byte-equal.
 */
class TagFeed
{
    public function __construct(
        private readonly int $manyPosts = 1_000,
        private readonly int $window = 5_000,
    ) {}

    /** @return StreamPage<TimelinePost> */
    public function __invoke(Member $viewer, string $tag, ?StreamCursor $before = null, int $perPage = RowsPage::DEFAULT): StreamPage
    {
        return $this->pageInWindow($viewer, $tag, $before, $perPage)
            ?? StreamQuery::older($this->query($viewer, $tag), $before, $perPage);
    }

    /**
     * The page looked for among the site's newest posts, which a tag in wide use soon fills, or null for
     * any other tag and when the window ends first. Asked by tag, every post carrying it is read and
     * sorted for each page (docs/internals/ordering.md, "A window of the axis").
     *
     * @return StreamPage<TimelinePost>|null
     */
    private function pageInWindow(Member $viewer, string $tag, ?StreamCursor $before, int $perPage): ?StreamPage
    {
        $inWideUse = DB::table('timeline_post_tags')
            ->where('tag', HashtagParser::normalize($tag))
            ->offset($this->manyPosts - 1)->limit(1)->get(['timeline_post_id'])->isNotEmpty();
        if (! $inWideUse) {
            return null;
        }

        $axis = TimelinePost::query()
            ->forceIndex(TimelinePost::TIME_AXIS_INDEX)
            ->whereNull('in_reply_to_id')
            ->whereNotNull('created_at')
            ->when($before !== null && is_int($before->id), fn (Builder $q) => $q
                ->where('created_at', '<=', $before->at)
                ->where(fn (Builder $q) => $q->where('created_at', '<', $before->at)->orWhere('id', '<', $before->id)))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        $edge = StreamWindow::edge($axis, $this->window);

        $query = $this->query($viewer, $tag)->forceIndex(TimelinePost::TIME_AXIS_INDEX);
        if ($edge !== null) {
            StreamWindow::from($query, $edge);
        }
        $page = StreamQuery::older($query, $before, $perPage);

        return $edge === null || $page->hasOlder ? $page : null;
    }

    /** @return EloquentCollection<int, TimelinePost> */
    public function newer(Member $viewer, string $tag, StreamCursor $after, int $limit = RowsPage::MAX): EloquentCollection
    {
        return StreamQuery::newer($this->query($viewer, $tag), $after, $limit);
    }

    public function countNewer(Member $viewer, string $tag, StreamCursor $after, int $cap): int
    {
        return StreamQuery::countNewer($this->query($viewer, $tag), $after, $cap);
    }

    /** @return Builder<TimelinePost> */
    private function query(Member $viewer, string $tag): Builder
    {
        $query = TimelinePost::query()
            ->whereNull('in_reply_to_id')
            ->whereExists(fn (QueryBuilder $sub) => $sub->select(DB::raw(1))
                ->from('timeline_post_tags')
                ->whereColumn('timeline_post_tags.timeline_post_id', 'timeline_posts.id')
                ->where('timeline_post_tags.tag', HashtagParser::normalize($tag)))
            ->with(['member.avatar.file', 'images.file', 'linkCard.image', 'mentions', 'tags'])
            ->withCount('replies');

        PostScope::readable($query, $viewer, Feature::Friend->enabled());

        return $query;
    }
}
