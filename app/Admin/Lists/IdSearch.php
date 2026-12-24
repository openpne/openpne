<?php

namespace App\Admin\Lists;

use Closure;
use Illuminate\Database\Eloquent\Builder;

/** A list's ID column as an exact-match search: a word that is not a whole number matches nothing here. */
final class IdSearch
{
    /** @return Closure(Builder<*>, string): Builder<*> for AdminList::searches() */
    public static function exact(): Closure
    {
        return function (Builder $query, string $search): Builder {
            $digits = mb_convert_kana($search, 'n');

            return preg_match('/^[1-9][0-9]{0,17}$/', $digits) === 1
                ? $query->whereKey((int) $digits)
                : $query->whereRaw('1 = 0');
        };
    }
}
