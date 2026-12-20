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

    /** Longer than MySQL's default lock wait (50 s), the longest a save is expected to wait for its id. */
    public const LOOKBACK_SECONDS = 60;

    /**
     * The builder carries only the viewer's visibility conditions, so a hidden row never decides where a page stops.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $visible
     * @param  array<int|string, mixed>  $with
     * @param  array<int|string, mixed>  $withCount
     * @return array{rows: Collection<int, TModel>, hasMore: bool}
     */
    public static function page(Builder $visible, ?int $after, array $with = [], array $withCount = []): array
    {
        // Compared as the stored wall-clock text, so a clock set back stalls the feed rather than lifting the wait.
        $cutoff = $visible->getModel()->fromDateTime(now()->subSeconds(self::SETTLE_SECONDS));
        $key = $visible->getModel()->getQualifiedKeyName();
        $wrappedKey = $visible->getQuery()->getGrammar()->wrap($key);
        $rows = (clone $visible)->with($with)->withCount($withCount);

        if ($after !== null) {
            $kept = $rows->where($key, '>', $after)->orderBy($key)->limit(self::SIZE + 1)->get()
                ->takeWhile(fn (Model $row): bool => strcmp($row->getRawOriginal('created_at'), $cutoff) <= 0);

            return ['rows' => $kept->take(self::SIZE)->values(), 'hasMore' => $kept->count() > self::SIZE];
        }

        // No position yet: the newest rows below the first unsettled one, found within the lookback
        // rather than across the table, in one statement so all three reads share a snapshot.
        $lookback = $visible->getModel()->newQuery()->toBase()
            ->select($key)->where('created_at', '<=', $visible->getModel()->fromDateTime(now()->subSeconds(self::SETTLE_SECONDS + self::LOOKBACK_SECONDS)))
            ->orderByDesc($key)->limit(1);
        $firstUnsettled = (clone $visible)->toBase()
            ->selectRaw("min({$wrappedKey})")
            ->whereRaw("{$wrappedKey} > coalesce((".$lookback->toSql().'), 0)', $lookback->getBindings())
            ->where('created_at', '>', $cutoff);
        $newest = $rows
            ->whereRaw("{$wrappedKey} < coalesce((".$firstUnsettled->toSql().'), ?)', [...$firstUnsettled->getBindings(), PHP_INT_MAX])
            ->orderByDesc($key)->limit(self::SIZE)->get();

        return ['rows' => $newest->reverse()->values(), 'hasMore' => false];
    }
}
