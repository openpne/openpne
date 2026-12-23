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
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * One page of one kind, newest first, out of at most a window of its newest rows: a term nobody wrote
 * would otherwise read the whole table (docs/internals/search.md).
 */
class SearchEntries
{
    public const PER_PAGE = 20;

    /**
     * @param  non-empty-list<string>  $terms  as SearchDiaries::terms() splits them; all must match
     * @return SearchPage<Model>
     */
    public function __invoke(Member $viewer, SearchKind $kind, array $terms, ?StreamCursor $before = null, ?int $window = null, int $perPage = self::PER_PAGE): SearchPage
    {
        $column = self::timeColumn($kind);
        $read = $this->axis($kind, $column, $before);
        $edge = $this->edge($read, $column, $window ?? $kind->window());

        $query = clone $read;
        if ($edge !== null) {
            $query->where($column, '>=', $edge->at)
                ->where(fn (Builder $q) => $q->where($column, '>', $edge->at)->orWhere('id', '>=', $edge->id));
        }
        $this->readable($query, $kind, $viewer);
        $this->match($query, $kind, $terms);

        $found = $query->limit($perPage + 1)->get();
        $full = $found->count() > $perPage;
        $found = $found->take($perPage);

        return new SearchPage(
            $this->rows($kind, $found->modelKeys()),
            $full ? StreamCursor::of($found->last(), $column) : $edge,
            $full ? null : $edge?->at,
        );
    }

    private static function timeColumn(SearchKind $kind): string
    {
        return match ($kind) {
            SearchKind::Topic, SearchKind::Event => 'bumped_at',
            default => 'created_at',
        };
    }

    /**
     * The kind's rows from the cursor back, keys and times alone. The index is named because MySQL and
     * MariaDB each take another plan for one of the two reads, and then read the whole table.
     *
     * @return Builder<covariant Model>
     */
    private function axis(SearchKind $kind, string $column, ?StreamCursor $before): Builder
    {
        [$query, $index] = match ($kind) {
            SearchKind::Diary => [
                Diary::query()->when(DiarySearch::periodLowerBound(), fn (Builder $q, $lower) => $q->where('created_at', '>=', $lower)),
                'diaries_created_at_id_index',
            ],
            SearchKind::Timeline => [TimelinePost::query()->whereNull('in_reply_to_id'), 'timeline_posts_in_reply_to_id_created_at_id_index'],
            SearchKind::Topic => [GroupTopic::query(), 'group_topics_bumped_at_id_index'],
            SearchKind::Event => [GroupEvent::query(), 'group_events_bumped_at_id_index'],
            SearchKind::Group => [Group::query(), 'groups_created_at_id_index'],
        };

        $query->forceIndex($index)->select(['id', $column])->orderByDesc($column)->orderByDesc('id');

        // The shape docs/internals/ordering.md gives under "Keyset and offset".
        return $before === null || ! is_int($before->id)
            ? $query->whereNotNull($column)
            : $query->where($column, '<=', $before->at)
                ->where(fn (Builder $q) => $q->where($column, '<', $before->at)->orWhere('id', '<', $before->id));
    }

    /**
     * The last row the window holds, or null when it holds everything left.
     *
     * @param  Builder<covariant Model>  $read
     */
    private function edge(Builder $read, string $column, int $window): ?StreamCursor
    {
        $rows = (clone $read)->offset($window - 1)->limit(2)->get();

        return $rows->count() === 2 ? StreamCursor::of($rows->first(), $column) : null;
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
     * What the rows are drawn with, read for the page's keys alone
     * (docs/internals/ordering.md, "Counts after the cut").
     *
     * @param  list<int>  $ids  newest first
     * @return Collection<int, covariant Model>
     */
    private function rows(SearchKind $kind, array $ids): Collection
    {
        $query = match ($kind) {
            SearchKind::Diary => Diary::query()->with(['member.avatar.file', 'images.file'])->withCount(['comments', 'pictures']),
            SearchKind::Timeline => TimelinePost::query()->with(['member.avatar.file', 'images.file', 'linkCard.image', 'mentions', 'tags'])->withCount('replies'),
            SearchKind::Topic => GroupTopic::query()->with('group.image')->withCount('comments'),
            SearchKind::Event => GroupEvent::query()->with('group.image')->withCount(['comments', 'participants']),
            SearchKind::Group => Group::query()->with(['category', 'image'])->withCount('members'),
        };
        $position = array_flip($ids);

        return $query->whereKey($ids)->get()
            ->sortBy(fn (Model $row): int => $position[$row->getKey()])
            ->values();
    }
}
