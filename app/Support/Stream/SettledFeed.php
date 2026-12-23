<?php

declare(strict_types=1);

namespace App\Support\Stream;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** See docs/internals/mcp.md, "New comments". */
final class SettledFeed
{
    public const SIZE = 50;

    public const SETTLE_SECONDS = 15;

    /** A margin for a save's wait between its stamp and its id, not a bound (docs/internals/mcp.md, "New comments"). */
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
        $cutoff = self::cutoff($visible->getModel());
        $key = $visible->getModel()->getQualifiedKeyName();
        $wrappedKey = $visible->getQuery()->getGrammar()->wrap($key);
        // The ids first and the rows after: a count in the projection can run for every candidate (docs/internals/ordering.md, "Counts after the cut").
        $rows = fn (Collection $ids): Collection => $ids->isEmpty()
            ? $visible->getModel()->newCollection()
            : (clone $visible)->with($with)->withCount($withCount)->whereIn($key, $ids)->orderBy($key)->get();

        if ($after !== null) {
            $kept = (clone $visible)->toBase()->select([$key, $visible->qualifyColumn('created_at')])
                ->where($key, '>', $after)->orderBy($key)->limit(self::SIZE + 1)->get()
                ->takeWhile(fn (object $row): bool => strcmp($row->created_at, $cutoff) <= 0);

            return [
                'rows' => $rows($kept->take(self::SIZE)->pluck($visible->getModel()->getKeyName())),
                'hasMore' => $kept->count() > self::SIZE,
            ];
        }

        // Read on its own and handed on as a value: MariaDB does not start a range at a subquery's answer and
        // reads the whole table. A floor older than the statement below only makes it look further down.
        $floor = (clone $visible)->toBase()
            ->where('created_at', '<=', $visible->getModel()->fromDateTime(now()->subSeconds(self::SETTLE_SECONDS + self::LOOKBACK_SECONDS)))
            ->orderByDesc($key)->value($key) ?? 0;
        // One statement, so the first unsettled id and the page share a snapshot.
        $firstUnsettled = (clone $visible)->toBase()
            ->selectRaw("min({$wrappedKey})")
            ->where($key, '>', $floor)
            ->where('created_at', '>', $cutoff);
        $newest = (clone $visible)->toBase()
            ->whereRaw("{$wrappedKey} < coalesce((".$firstUnsettled->toSql().'), ?)', [...$firstUnsettled->getBindings(), PHP_INT_MAX])
            ->orderByDesc($key)->limit(self::SIZE)->pluck($key);

        return ['rows' => $rows($newest), 'hasMore' => false];
    }

    /** Compared as the stored wall-clock text, so a clock set back stalls a feed rather than lifting the wait. */
    public static function cutoff(Model $model): string
    {
        return $model->fromDateTime(now()->subSeconds(self::SETTLE_SECONDS));
    }

    /**
     * A first position for page(), from rows the caller already read: every visible row younger than
     * $cutoff must be among them, which a newest-first page that reaches a settled row guarantees.
     *
     * @param  Collection<int, Model>  $rows
     */
    public static function startAmong(Collection $rows, string $cutoff): ?int
    {
        $ids = $rows->map(fn (Model $row): int => (int) $row->getKey());
        $firstUnsettled = $rows->filter(fn (Model $row): bool => strcmp($row->getRawOriginal('created_at'), $cutoff) > 0)
            ->map(fn (Model $row): int => (int) $row->getKey())->min() ?? PHP_INT_MAX;
        $start = $ids->filter(fn (int $id): bool => $id < $firstUnsettled)->max();

        return $start === null ? null : (int) $start;
    }

    /**
     * A first position for page() over the whole of $visible: the newest settled row below the first
     * unsettled one, in one statement so both halves share a snapshot.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $visible
     */
    public static function start(Builder $visible): ?int
    {
        $cutoff = self::cutoff($visible->getModel());
        $key = $visible->getModel()->getQualifiedKeyName();
        $wrappedKey = $visible->getQuery()->getGrammar()->wrap($key);
        $time = $visible->qualifyColumn('created_at');
        $firstUnsettled = (clone $visible)->toBase()
            ->selectRaw("min({$wrappedKey})")
            ->where($time, '>', $cutoff);
        $start = (clone $visible)->toBase()
            ->whereRaw("{$wrappedKey} < coalesce((".$firstUnsettled->toSql().'), ?)', [...$firstUnsettled->getBindings(), PHP_INT_MAX])
            ->orderByDesc($time)->orderByDesc($key)
            ->value($key);

        return $start === null ? null : (int) $start;
    }
}
