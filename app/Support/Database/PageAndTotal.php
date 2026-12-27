<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * paginate() for a condition no index serves. It counts first and reads the page after, and with few matches
 * each of the two reads the whole table; here the page and the total come out of one read
 * (docs/internals/search.md, "The screens with a total").
 */
final class PageAndTotal
{
    /**
     * The keys of the page, newest first.
     *
     * @param  Builder<covariant Model>  $query  in no order, with nothing selected
     * @param  string  $time  the column it is ordered by, before the key
     * @return LengthAwarePaginator<int, int>
     */
    public static function keys(Builder $query, string $time, int $perPage): LengthAwarePaginator
    {
        $page = LengthAwarePaginator::resolveCurrentPage();
        $key = $query->getModel()->getKeyName();

        // Ordered outside: beside the count, the order makes MySQL walk the index on it and look every row up.
        $matched = (clone $query)->select([$key, $time])->selectRaw('COUNT(*) OVER () AS total');
        $rows = $query->getConnection()->query()->fromSub($matched, 'matched')->select([$key, 'total'])
            ->orderByDesc($time)->orderByDesc($key)->forPage($page, $perPage)->get();
        // Past the last page no row is there to carry the total.
        $total = $rows->isEmpty()
            ? ($page === 1 ? 0 : $query->toBase()->getCountForPagination())
            : (int) $rows->first()->total;

        return new LengthAwarePaginator($rows->pluck($key), $total, $perPage, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]);
    }
}
