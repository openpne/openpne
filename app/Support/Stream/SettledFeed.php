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

    /** What a tool that answers page() tells its caller. */
    public const WAIT = 'New ones come at once, unless one just before them is still being saved or was deleted: then they come after up to about '.self::SETTLE_SECONDS.' seconds, and one that takes longer to save can be missed.';

    /** A margin for a save's wait between its stamp and its id, not a bound (docs/internals/mcp.md, "New comments"). */
    public const LOOKBACK_SECONDS = 60;

    /** Far longer than any save, so a gap below a row this old is a row that is gone. */
    private const FORGET_SECONDS = 600;

    /** The most ids read to see that none is missing; a longer burst waits as if one were. */
    private const RUN = 1000;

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
            ['kept' => $kept, 'end' => $end] = self::ahead($visible, $after);
            if ($end !== null) {
                $kept = $kept->filter(fn (int $id): bool => $id <= $end);
            }

            return [
                'rows' => $rows($kept->take(self::SIZE)),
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

    /**
     * page() for a reader who has one thread in front of them: nothing is held back, and only the
     * position stays below a missing id, so what is above it comes again with the next page.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $visible
     * @param  array<int|string, mixed>  $with
     * @return array{rows: Collection<int, TModel>, hasMore: bool, position: int}
     */
    public static function wholePage(Builder $visible, int $after, array $with = []): array
    {
        ['kept' => $kept, 'end' => $end] = self::ahead($visible, $after);
        $shown = $kept->take(self::SIZE);
        $passed = $end === null ? $shown : $shown->filter(fn (int $id): bool => $id <= $end);

        return [
            'rows' => (clone $visible)->with($with)->whereKey($shown->all())->orderBy($visible->getModel()->getQualifiedKeyName())->get(),
            // Not while the position is short of the page: asked again at once, the same page would come.
            'hasMore' => $kept->count() > self::SIZE && $passed->count() === $shown->count(),
            'position' => $passed->last() ?? $after,
        ];
    }

    /**
     * The next ids past a position, one more than a page, and the last a position may pass: null when it may pass them all.
     *
     * @param  Builder<covariant Model>  $visible
     * @return array{kept: Collection<int, int>, end: int|null}
     */
    private static function ahead(Builder $visible, int $after): array
    {
        $model = $visible->getModel();
        $key = $model->getQualifiedKeyName();
        $cutoff = self::cutoff($model);
        $read = fn (): Collection => (clone $visible)->toBase()->where($key, '>', $after)->orderBy($key)->limit(self::SIZE + 1)
            ->get([$key, $visible->qualifyColumn('created_at')]);
        $ids = fn (Collection $rows): Collection => $rows->pluck($model->getKeyName())->map(fn (mixed $id): int => (int) $id)->values();

        $rows = $read();
        $settled = $rows->takeUntil(fn (object $row): bool => strcmp($row->created_at, $cutoff) > 0);
        if ($settled->count() === $rows->count()) {
            return ['kept' => $ids($rows), 'end' => null];
        }

        // The run of ids is read before the page: a row committed in between is then on the page or above its end.
        $end = self::unbrokenEnd($model, $ids($settled)->last() ?? $after, (int) $rows[$settled->count()]->{$model->getKeyName()});

        return ['kept' => $ids($read()), 'end' => $end];
    }

    /**
     * The last id up to which none is missing, counted from $from: a row still being saved holds an id
     * nobody can read yet, so where every id is there, nothing can appear below. Read over the whole
     * table, since a row the viewer cannot read has an id too. Such a row excuses a gap below it only
     * after FORGET_SECONDS: at SETTLE_SECONDS it would let a younger row out past a slow save.
     */
    private static function unbrokenEnd(Model $model, int $from, int $unsettled): int
    {
        $key = $model->getKeyName();
        $table = $model->getConnection()->table($model->getTable());
        $end = max($from, (int) (clone $table)->where($key, '<', $unsettled)->where($key, '>', $from)
            ->where('created_at', '<=', $model->fromDateTime(now()->subSeconds(self::FORGET_SECONDS)))
            ->orderByDesc($key)->value($key));

        foreach ((clone $table)->where($key, '>', $end)->orderBy($key)->limit(self::RUN)->pluck($key) as $id) {
            if ((int) $id !== $end + 1) {
                break;
            }
            $end++;
        }

        return $end;
    }

    /** Compared as the stored wall-clock text, so a clock set back lengthens the wait rather than lifting it. */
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
