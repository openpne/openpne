<?php

declare(strict_types=1);

namespace App\Features\Search\Queries;

use App\Features\Search\Data\SearchPage;
use App\Support\Stream\StreamCursor;
use Closure;
use Illuminate\Database\Eloquent\Model;

/**
 * Window after window for a request that asks for older entries, until its page is full, nothing is left or
 * its time is spent. A first request reads one window (docs/internals/search.md, "Reading on"), and a page
 * restored from history as many as give back the rows it held.
 */
final class ReadOn
{
    /** No window starts after this many seconds; the one under way is finished. */
    public const float SECONDS = 1.0;

    /**
     * @template TModel of Model
     *
     * @param  Closure(?StreamCursor, int): SearchPage<TModel>  $window  one window from the cursor back, with so many rows at most
     * @return SearchPage<TModel>
     */
    public static function from(?StreamCursor $before, int $perPage, Closure $window, float $seconds = self::SECONDS, int $held = 0): SearchPage
    {
        $start = hrtime(true);
        $page = $window($before, $perPage);
        $wanted = $before === null ? $held : $perPage;

        while ($page->searchedTo !== null
            && $page->rows->count() < $wanted
            && (hrtime(true) - $start) / 1e9 < $seconds
        ) {
            $older = $window($page->next, $perPage - $page->rows->count());
            // A topic whose newest comment is deleted between two windows moves back and is read again.
            $page = new SearchPage($page->rows->except($older->rows->modelKeys())->values()->concat($older->rows), $older->next, $older->searchedTo);
        }

        return $page;
    }
}
