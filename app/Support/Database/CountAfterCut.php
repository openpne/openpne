<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The counts of a list, read once its rows are chosen (docs/internals/ordering.md, "Counts after the cut").
 * Eloquent's loadCount() throws when one of them was deleted between the two reads: a friend who withdrew,
 * an event taken down. That row counts nothing here.
 */
final class CountAfterCut
{
    /**
     * @template TModel of Model
     *
     * @param  Collection<int, TModel>  $rows
     * @return Collection<int, TModel>
     */
    public static function load(Collection $rows, string ...$relations): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }

        $model = $rows->first();
        $counted = $model->newQueryWithoutScopes()->whereKey($rows->modelKeys())
            ->select($model->getQualifiedKeyName())->withCount($relations)->get()->keyBy($model->getKeyName());

        foreach ($rows as $row) {
            foreach ($relations as $relation) {
                $name = Str::snake($relation).'_count';
                $row->setAttribute($name, (int) $counted->get($row->getKey())?->getAttribute($name))->syncOriginalAttribute($name);
            }
        }

        return $rows;
    }
}
