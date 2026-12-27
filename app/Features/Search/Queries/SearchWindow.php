<?php

declare(strict_types=1);

namespace App\Features\Search\Queries;

use App\Features\Search\Data\SearchPage;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamWindow;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One page of matches, newest first, out of at most a window of the newest rows: a term nobody wrote
 * would otherwise read every row there is (docs/internals/search.md, "One window per request").
 */
final class SearchWindow
{
    /**
     * The index is named because MySQL and MariaDB each take another plan for one of the two reads,
     * and then read every row.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows  what the window counts, in no order yet
     * @param  string  $index  the one that ends in ($column, id)
     * @param  Closure(Builder<TModel>): mixed  $match  narrows the window's rows to the ones to list
     * @return SearchPage<TModel> the rows with their key and time alone
     */
    public static function read(Builder $rows, string $index, string $column, ?StreamCursor $before, int $window, int $perPage, Closure $match): SearchPage
    {
        $edge = self::cut($rows, $index, $column, $before, $window);
        $match($rows);

        $found = $rows->limit($perPage + 1)->get();
        $full = $found->count() > $perPage;
        $found = $found->take($perPage);

        return new SearchPage(
            $found,
            $full ? StreamCursor::of($found->last(), $column) : $edge,
            $full ? null : $edge?->at,
        );
    }

    /**
     * Narrows the rows to one window, newest first.
     *
     * @param  Builder<covariant Model>  $rows
     * @return StreamCursor|null the window's last row, or null when nothing is older
     */
    public static function cut(Builder $rows, string $index, string $column, ?StreamCursor $before, int $window): ?StreamCursor
    {
        $rows->forceIndex($index)->select(['id', $column])->orderByDesc($column)->orderByDesc('id');

        // The shape docs/internals/ordering.md gives under "Keyset and offset".
        $before === null || ! is_int($before->id)
            ? $rows->whereNotNull($column)
            : $rows->where($column, '<=', $before->at)
                ->where(fn (Builder $q) => $q->where($column, '<', $before->at)->orWhere('id', '<', $before->id));

        $edge = StreamWindow::edge($rows, $window, $column);
        if ($edge !== null) {
            StreamWindow::from($rows, $edge, $column);
        }

        return $edge;
    }

    /**
     * The page with what its rows are drawn with, read for the page's keys alone
     * (docs/internals/ordering.md, "Counts after the cut").
     *
     * @template TModel of Model
     *
     * @param  SearchPage<TModel>  $page
     * @param  Builder<TModel>  $rows
     * @return SearchPage<TModel>
     */
    public static function hydrate(SearchPage $page, Builder $rows): SearchPage
    {
        $ids = $page->rows->modelKeys();
        $position = array_flip($ids);

        return new SearchPage(
            $rows->whereKey($ids)->get()->sortBy(fn (Model $row): int => $position[$row->getKey()])->values(),
            $page->next,
            $page->searchedTo,
        );
    }
}
