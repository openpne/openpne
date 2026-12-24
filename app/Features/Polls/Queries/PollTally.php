<?php

declare(strict_types=1);

namespace App\Features\Polls\Queries;

use App\Models\Member;

/** Every array is by option; one nobody chose has no key. */
final readonly class PollTally
{
    /**
     * @param  array<int, int>  $counts
     * @param  list<int>  $mine
     * @param  array<int, list<Member>>  $faces  the last to choose it; empty where names are not shown
     */
    public function __construct(public int $voters, public array $counts, public array $mine, public array $faces) {}
}
