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

    /**
     * Of words that were not found together, the kinds that hold each alone, the most telling word first: the one fewest kinds have, then the longest.
     * Each word has its share of the time, so that a common one does not use up that of the rest.
     *
     * @param  non-empty-list<string>  $terms
     * @param  list<SearchKind>  $kinds
     * @return list<array{term: string, kinds: non-empty-list<SearchKind>}>
     */
    public function eachAlone(Member $viewer, array $terms, array $kinds, float $seconds = self::SECONDS): array
    {
        $end = hrtime(true) / 1e9 + $seconds;
        $left = count($terms);
        $found = [];
        foreach ($terms as $term) {
            $in = $this($viewer, [$term], $kinds, ($end - hrtime(true) / 1e9) / $left--);
            if ($in !== []) {
                $found[] = ['term' => $term, 'kinds' => $in];
            }
        }
        usort($found, static fn (array $a, array $b): int => [count($a['kinds']), -mb_strlen($a['term'])] <=> [count($b['kinds']), -mb_strlen($b['term'])]);

        return $found;
    }

    /** Members are a tab beside the kinds, searched by the name alone. */
    public function member(Member $viewer, string $keyword): bool
    {
        return ($this->members)($viewer, $keyword, [], [], perPage: 1)->total() > 0;
    }
}
