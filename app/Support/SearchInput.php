<?php

namespace App\Support;

use App\Support\Database\SearchCollation;
use Illuminate\Support\Facades\DB;

/** See docs/internals/text-comparison.md, "Search limits". */
final class SearchInput
{
    /** Code points of one field, spaces included. */
    public const MAX_LENGTH = 100;

    public const MAX_TERMS = 10;

    /** Of all the terms of one search together, as repetition() counts it. */
    public const MAX_REPETITION = 16;

    /**
     * For a field searched as one term; a field split into terms calls the three checks itself.
     *
     * @throws SearchInputRejected
     */
    public static function ensureTerm(string $value): void
    {
        self::ensureLength($value);
        self::ensureVaried([$value]);
    }

    /** @throws SearchInputRejected */
    public static function ensureLength(string $value): void
    {
        if (mb_strlen($value) > self::MAX_LENGTH) {
            throw new SearchInputRejected(__('Search with up to :max characters.', ['max' => self::MAX_LENGTH]));
        }
    }

    /**
     * @param  list<string>  $terms
     *
     * @throws SearchInputRejected
     */
    public static function ensureTermCount(array $terms): void
    {
        if (count($terms) > self::MAX_TERMS) {
            throw new SearchInputRejected(__('Search with up to :max keywords.', ['max' => self::MAX_TERMS]));
        }
    }

    /**
     * @param  list<string>  $terms
     *
     * @throws SearchInputRejected
     */
    public static function ensureVaried(array $terms): void
    {
        // A term's repetition is below its length, so the usual search asks the database nothing.
        if (mb_strlen(implode('', $terms)) <= self::MAX_REPETITION) {
            return;
        }

        $keys = SearchCollation::characterKeys(DB::connection(), array_values(array_unique(mb_str_split(implode('', $terms)))));
        $repetition = 0.0;
        foreach ($terms as $term) {
            $repetition += self::repetition(array_map(fn (string $character): string => $keys[$character], mb_str_split($term)));
        }

        if ($repetition > self::MAX_REPETITION) {
            throw new SearchInputRejected(__('Search with fewer repeated characters.'));
        }
    }

    /**
     * Sums 1/period - 1/length over the prefixes of a term: 0 when nothing repeats, close to the
     * length for one character throughout, about half of it for two in turn.
     *
     * @param  list<string>  $characters
     */
    private static function repetition(array $characters): float
    {
        $sum = 0.0;
        $borders = [0];
        $border = 0;
        for ($i = 1, $length = count($characters); $i < $length; $i++) {
            while ($border > 0 && $characters[$i] !== $characters[$border]) {
                $border = $borders[$border - 1];
            }
            if ($characters[$i] === $characters[$border]) {
                $border++;
            }
            $borders[$i] = $border;
            $sum += 1 / ($i + 1 - $border) - 1 / ($i + 1);
        }

        return $sum;
    }
}
