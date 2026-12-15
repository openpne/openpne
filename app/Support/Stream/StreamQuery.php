<?php

namespace App\Support\Stream;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use InvalidArgumentException;

/**
 * The keyset comparison is `t <= ? AND (t < ? OR id < ?)`: MySQL 8.4 plans a row constructor behind an
 * equality prefix as a filter, and SQLite turns the OR form into a scan (docs/internals/ordering.md,
 * "Keyset and offset").
 */
final class StreamQuery
{
    /**
     * Consumes the query: the order is replaced and the predicate and limit are added, so a top-level
     * `orWhere`, which would absorb the predicate and re-serve rows, is refused. A row whose time
     * column is NULL is left out, having no place in the order.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>|HasOneOrMany<TModel, *, *>  $query
     * @param  string  $column  unqualified
     * @return StreamPage<TModel>
     */
    public static function older(Builder|HasOneOrMany $query, ?StreamCursor $before, int $perPage, string $column = 'created_at'): StreamPage
    {
        if ($perPage < 1) {
            throw new InvalidArgumentException('A stream page holds at least one row.');
        }

        $builder = $query instanceof HasOneOrMany ? $query->getQuery() : $query;
        // A cursor of the other key type reads as no cursor: compared against the key it would drop or repeat the boundary second.
        if ($before !== null && is_int($before->id) !== ($builder->getModel()->getKeyType() === 'int')) {
            $before = null;
        }
        foreach ($builder->getQuery()->wheres as $where) {
            if (($where['boolean'] ?? 'and') === 'or') {
                throw new InvalidArgumentException('A stream query groups its own OR clauses.');
            }
        }
        $time = $builder->qualifyColumn($column);
        $key = $builder->getModel()->getQualifiedKeyName();

        if ($before === null) {
            $builder->whereNotNull($time);
        } else {
            $builder
                ->where($time, '<=', $before->at)
                ->where(fn (Builder $q) => $q
                    ->where($time, '<', $before->at)
                    ->orWhere($key, '<', $before->id));
        }

        $rows = $builder
            ->reorder()
            ->orderByDesc($time)
            ->orderByDesc($key)
            ->limit($perPage + 1)
            ->get();

        return new StreamPage($rows->take($perPage)->values(), $rows->count() > $perPage, $column);
    }

    /**
     * The rows strictly after $after, newest first: the $limit nearest to it rather than the newest,
     * so a burst larger than $limit reaches a polled list without a gap; after the origin, which an
     * empty list polls from, the newest, as a reload would show. Consumes the query as older() does.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Collection<int, TModel>
     */
    public static function newer(Builder $query, StreamCursor $after, int $limit, string $column = 'created_at'): Collection
    {
        $time = self::after($query, $after, $column);
        if ($after->isOrigin()) {
            return $query->reorder()->orderByDesc($time)->orderByDesc($query->getModel()->getQualifiedKeyName())->limit($limit)->get()->values();
        }

        return $query
            ->reorder()
            ->orderBy($time)
            ->orderBy($query->getModel()->getQualifiedKeyName())
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * How many rows lie after $after, counted up to $cap; the query's eager loads and selected
     * counts are dropped, since only the keys are read.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     */
    public static function countNewer(Builder $query, StreamCursor $after, int $cap, string $column = 'created_at'): int
    {
        self::after($query, $after, $column);
        $key = $query->getModel()->getQualifiedKeyName();

        return $query->toBase()->select($key)->limit($cap)->get()->count();
    }

    /**
     * `t >= ? AND (t > ? OR id > ?)`, the mirror of older()'s comparison.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @return string the qualified time column
     */
    private static function after(Builder $query, StreamCursor $after, string $column): string
    {
        if (is_int($after->id) !== ($query->getModel()->getKeyType() === 'int')) {
            throw new InvalidArgumentException('The cursor names a key of another type.');
        }
        foreach ($query->getQuery()->wheres as $where) {
            if (($where['boolean'] ?? 'and') === 'or') {
                throw new InvalidArgumentException('A stream query groups its own OR clauses.');
            }
        }
        $time = $query->qualifyColumn($column);
        $key = $query->getModel()->getQualifiedKeyName();

        $query
            ->where($time, '>=', $after->at)
            ->where(fn (Builder $q) => $q
                ->where($time, '>', $after->at)
                ->orWhere($key, '>', $after->id));

        return $time;
    }
}
