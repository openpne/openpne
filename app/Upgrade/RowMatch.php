<?php

namespace App\Upgrade;

use Closure;

/**
 * The target columns verify compares row by row with what the step's mapping gives the live source.
 * $keys identify a row; each is an integer or a word the mapping writes, so it is compared as it is and
 * the target's index serves it. $values are compared as bytes.
 */
final class RowMatch
{
    /**
     * @param  list<string>  $keys
     * @param  list<string>  $values
     * @param  string|null  $where  SQL boolean over the mapped target columns, leaving out rows verify should not hold to the source
     * @param  (Closure(object, object): bool)|null  $same  whether a mapped row and the target row under its keys mean the same although their bytes differ; only for a step with few rows, as each differing one is read
     */
    public function __construct(
        public readonly array $keys,
        public readonly array $values = [],
        public readonly ?string $where = null,
        public readonly ?Closure $same = null,
    ) {}
}
