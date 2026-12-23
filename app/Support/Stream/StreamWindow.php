<?php

declare(strict_types=1);

namespace App\Support\Stream;

use Illuminate\Database\Eloquent\Builder;

/**
 * The newest rows of a time axis, cut by their number before anything is asked of them, so a read whose
 * matches may be rare costs a known amount (docs/internals/ordering.md, "A window of the axis").
 */
final class StreamWindow
{
    /**
     * The last row of the $rows newest, or null when $axis holds no more than those.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $axis  ordered newest first, with no condition its index does not hold
     */
    public static function edge(Builder $axis, int $rows, string $column = 'created_at'): ?StreamCursor
    {
        $last = (clone $axis)->select([$axis->getModel()->getKeyName(), $column])->offset($rows - 1)->limit(2)->get();

        return $last->count() === 2 ? StreamCursor::of($last->first(), $column) : null;
    }

    /**
     * Keeps $edge and the rows newer than it.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    public static function from(Builder $query, StreamCursor $edge, string $column = 'created_at'): void
    {
        $time = $query->qualifyColumn($column);
        $key = $query->getModel()->getQualifiedKeyName();

        $query->where($time, '>=', $edge->at)
            ->where(fn (Builder $q) => $q->where($time, '>', $edge->at)->orWhere($key, '>=', $edge->id));
    }
}
