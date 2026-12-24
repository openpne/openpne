<?php

namespace App\Filament\Support;

use App\Support\Database\SearchCollation;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Filament still splits the words and ORs the columns; only the comparison of one word with one
 * attribute is SearchCollation's (docs/internals/text-comparison.md, "Filament").
 */
final class CollatedSearch
{
    /** @return Closure(Builder<*>, string): Builder<*> a column's searchable(query:) */
    public static function on(string $attribute): Closure
    {
        return fn (Builder $query, string $search): Builder => self::apply($query, $attribute, $search);
    }

    /** @return Closure(Builder<*>, string): Builder<*> a searchable(query:) matching either attribute */
    public static function onEither(string $attribute, string $other): Closure
    {
        return fn (Builder $query, string $search): Builder => self::apply(self::apply($query, $attribute, $search), $other, $search, 'or');
    }

    /**
     * @param  Builder<*>  $query
     * @param  string  $attribute  a column, or belongsTo.column to search through the parent, at any depth
     * @return Builder<*>
     */
    public static function apply(Builder $query, string $attribute, string $search, string $boolean = 'and'): Builder
    {
        if (! str_contains($attribute, '.')) {
            return SearchCollation::whereContains($query, $query->qualifyColumn($attribute), $search, $boolean);
        }

        // The matching parents once, not each row's own parent: a comment list would otherwise read a diary's
        // body again for every comment on it. MySQL goes back to that for a page of the list unless told not to;
        // the other engines read the hint as a comment.
        [$relationship, $of] = explode('.', $attribute, 2);
        /** @var BelongsTo<*, *> $parent */
        $parent = Relation::noConstraints(fn (): BelongsTo => $query->getModel()->{$relationship}());

        $matching = self::apply($parent->getRelated()->newQuery(), $of, $search);
        $key = $matching->getQuery()->getGrammar()->wrap($parent->getQualifiedOwnerKeyName());

        return $query->whereIn($parent->getQualifiedForeignKeyName(), $matching->selectRaw("/*+ SUBQUERY(MATERIALIZATION) */ {$key}"), $boolean);
    }
}
