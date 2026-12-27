<?php

declare(strict_types=1);

namespace App\Features\Search\Queries;

use App\Features\Member\Queries\SearchMembers;
use App\Features\Search\SearchKind;
use App\Models\Member;

/**
 * Which other kinds do hold what a search found nothing for, so that nobody has to try one tab after another
 * (docs/internals/search.md, "Found elsewhere").
 */
class FoundElsewhere
{
    /** No kind is looked at after this many seconds; the ones left are not named, which says nothing of them. */
    private const float SECONDS = 0.5;

    public function __construct(private readonly SearchEntries $entries, private readonly SearchMembers $members) {}

    /**
     * @param  non-empty-list<string>  $terms
     * @param  list<SearchKind>  $kinds  in the order to look and to name them
     * @return list<SearchKind>
     */
    public function __invoke(Member $viewer, array $terms, array $kinds, float $seconds = self::SECONDS): array
    {
        $start = hrtime(true);

        return array_values(array_filter($kinds, fn (SearchKind $kind): bool => (hrtime(true) - $start) / 1e9 < $seconds
            && ($this->entries)($viewer, $kind, $terms, perPage: 1)->rows->isNotEmpty()));
    }

    /** Members are a tab beside the kinds, searched by the name alone. */
    public function member(Member $viewer, string $keyword): bool
    {
        return ($this->members)($viewer, $keyword, [], [], perPage: 1)->total() > 0;
    }
}
