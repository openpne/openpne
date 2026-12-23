<?php

declare(strict_types=1);

namespace App\Features\Search\Queries;

use App\Features\Diary\DiarySearch;
use App\Features\Diary\DiaryVisibilityScope;
use App\Features\Diary\Queries\SearchDiaries;
use App\Features\Group\BoardReadScope;
use App\Features\Search\Data\SearchPage;
use App\Features\Search\SearchKind;
use App\Features\Timeline\TimelineFeedScope;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Database\SearchCollation;
use App\Support\Stream\StreamCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** One page of one kind, out of the rows its own site-wide list would show the reader (docs/internals/search.md). */
class SearchEntries
{
    public const PER_PAGE = 20;

    /**
     * @param  non-empty-list<string>  $terms  as SearchDiaries::terms() splits them; all must match
     * @return SearchPage<Model>
     */
    public function __invoke(Member $viewer, SearchKind $kind, array $terms, ?StreamCursor $before = null, ?int $window = null, int $perPage = self::PER_PAGE): SearchPage
    {
        [$rows, $index] = $this->axis($kind);

        $page = SearchWindow::read($rows, $index, self::timeColumn($kind), $before, $window ?? $kind->window(), $perPage, function (Builder $query) use ($kind, $viewer, $terms): void {
            $this->readable($query, $kind, $viewer);
            $this->match($query, $kind, $terms);
        });

        return SearchWindow::hydrate($page, $this->rows($kind));
    }

    private static function timeColumn(SearchKind $kind): string
    {
        return match ($kind) {
            SearchKind::Topic, SearchKind::Event => 'bumped_at',
            default => 'created_at',
        };
    }

    /**
     * The kind's rows, and the index on its time.
     *
     * @return array{Builder<covariant Model>, string}
     */
    private function axis(SearchKind $kind): array
    {
        return match ($kind) {
            SearchKind::Diary => [
                Diary::query()->when(DiarySearch::periodLowerBound(), fn (Builder $q, $lower) => $q->where('created_at', '>=', $lower)),
                'diaries_created_at_id_index',
            ],
            SearchKind::Timeline => [TimelinePost::query()->whereNull('in_reply_to_id'), 'timeline_posts_in_reply_to_id_created_at_id_index'],
            SearchKind::Topic => [GroupTopic::query(), 'group_topics_bumped_at_id_index'],
            SearchKind::Event => [GroupEvent::query(), 'group_events_bumped_at_id_index'],
            SearchKind::Group => [Group::query(), 'groups_created_at_id_index'],
        };
    }

    /** @param  Builder<covariant Model>  $query */
    private function readable(Builder $query, SearchKind $kind, Member $viewer): void
    {
        match ($kind) {
            SearchKind::Diary => DiaryVisibilityScope::applyFeed($query, $viewer),
            SearchKind::Timeline => TimelineFeedScope::apply($query, $viewer),
            SearchKind::Topic, SearchKind::Event => BoardReadScope::apply($query, $viewer),
            // The group list shows every group to every member.
            SearchKind::Group => null,
        };
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @param  list<string>  $terms
     */
    private function match(Builder $query, SearchKind $kind, array $terms): void
    {
        foreach ($terms as $term) {
            $query->where(fn (Builder $q) => match ($kind) {
                SearchKind::Diary => SearchCollation::orWhereBodyContains(SearchCollation::whereContains($q, 'title', $term), $term),
                SearchKind::Topic, SearchKind::Event => SearchCollation::orWhereBodyContains(SearchCollation::whereContains($q, 'name', $term), $term),
                SearchKind::Timeline => SearchCollation::whereContains($q, 'body', $term),
                SearchKind::Group => SearchCollation::whereContains($q, 'name', $term),
            });
        }
    }

    /**
     * What the rows are drawn with.
     *
     * @return Builder<covariant Model>
     */
    private function rows(SearchKind $kind): Builder
    {
        return match ($kind) {
            SearchKind::Diary => Diary::query()->with(['member.avatar.file', 'images.file'])->withCount(['comments', 'pictures']),
            SearchKind::Timeline => TimelinePost::query()->with(['member.avatar.file', 'images.file', 'linkCard.image', 'mentions', 'tags'])->withCount('replies'),
            SearchKind::Topic => GroupTopic::query()->with('group.image')->withCount('comments'),
            SearchKind::Event => GroupEvent::query()->with('group.image')->withCount(['comments', 'participants']),
            SearchKind::Group => Group::query()->with(['category', 'image'])->withCount('members'),
        };
    }
}
