<?php

namespace App\Upgrade;

/**
 * The target columns verify compares row by row with what the step's mapping gives the live source:
 * together $ids and $names must identify a row. $ids are integers compared as they are, so the target's
 * index serves them; the rest are compared as bytes.
 */
final class RowMatch
{
    /**
     * @param  list<string>  $ids
     * @param  list<string>  $names
     * @param  list<string>  $values
     * @param  string|null  $where  SQL boolean over the mapped target columns, leaving out rows a later pass rewrites
     */
    public function __construct(
        public readonly array $ids = [],
        public readonly array $names = [],
        public readonly array $values = [],
        public readonly ?string $where = null,
    ) {}
}
