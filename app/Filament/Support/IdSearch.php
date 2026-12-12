<?php

namespace App\Filament\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/** A table's ID column as an exact-match search: a word that is not a whole number matches nothing here. */
final class IdSearch
{
    /** @return Closure(Builder<*>, string): Builder<*> a column's searchable(query:) */
    public static function exact(): Closure
    {
        return fn (Builder $query, string $search): Builder => preg_match('/^[1-9][0-9]{0,17}$/', $search) === 1
            ? $query->whereKey((int) $search)
            : $query->whereRaw('1 = 0');
    }
}
