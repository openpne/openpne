<?php

declare(strict_types=1);

namespace App\Support\Stream;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Pages rows past an id, oldest first, stopping before the first visible row younger than
 * SETTLE_SECONDS (docs/internals/mcp.md, "New comments").
 */
final class SettledFeed
{
    public const SIZE = 50;

    public const SETTLE_SECONDS = 15;

    /**
     * The builder must admit only rows the viewer may read, so a hidden row never decides where a page stops.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $visible
     * @return array{rows: Collection<int, TModel>, hasMore: bool}
     */
    public static function page(Builder $visible, ?int $after): array
    {
        // Compared in PHP: created_at is the site's wall clock, which the database's own clock need not share.
        $cutoff = now()->subSeconds(self::SETTLE_SECONDS);
        $settled = fn (Model $row): bool => $row->created_at->lte($cutoff);
        $key = $visible->getModel()->getQualifiedKeyName();

        if ($after !== null) {
            $kept = $visible->where($key, '>', $after)->orderBy($key)->limit(self::SIZE + 1)->get()->takeWhile($settled);

            return ['rows' => $kept->take(self::SIZE)->values(), 'hasMore' => $kept->count() > self::SIZE];
        }

        // No position yet: the newest settled rows, as the start of the caller's walk.
        $newest = $visible->orderByDesc($key)->limit(2 * self::SIZE)->get();
        $stop = $newest->reject($settled)->min(fn (Model $row) => $row->getKey());
        $below = $stop === null ? $newest : $newest->filter(fn (Model $row) => $row->getKey() < $stop);

        return ['rows' => $below->take(self::SIZE)->reverse()->values(), 'hasMore' => false];
    }
}
