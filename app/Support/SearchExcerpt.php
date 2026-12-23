<?php

declare(strict_types=1);

namespace App\Support;

/** The stretch of a text around a search term found in it, on one line. */
final class SearchExcerpt
{
    private const LENGTH = 140;

    /** What stays in front of the term, so that it is read in its sentence and within the row's first line. */
    private const LEAD = 12;

    /**
     * Quotes the longest of the terms, which says more than a short one that stands everywhere. One
     * that only the database's comparison finds leaves the text's beginning.
     *
     * @param  list<string>  $terms
     */
    public static function of(string $text, array $terms): string
    {
        $line = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        usort($terms, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        $at = 0;
        foreach ($terms as $term) {
            $found = self::position($line, $term);
            if ($found !== null) {
                $at = $found;
                break;
            }
        }

        // The beginning is kept whenever it already shows the term.
        $lead = $at <= self::LEAD * 2 ? mb_substr($line, 0, $at) : implode('', array_slice(self::characters(mb_substr($line, 0, $at)), -self::LEAD));
        $rest = self::characters($lead.mb_substr($line, $at));
        $quote = implode('', array_slice($rest, 0, self::LENGTH));

        return (mb_strlen($lead) < $at ? '…' : '').$quote.(count($rest) > self::LENGTH ? '…' : '');
    }

    /** As typed before across kana and width, which not every engine takes for one (docs/internals/text-comparison.md, "Search and name order"). */
    private static function position(string $line, string $term): ?int
    {
        foreach ([self::lower(...), fn (string $text): string => self::lower(mb_convert_kana($text, 'KCas'))] as $fold) {
            $at = mb_strpos($fold($line), $fold($term));
            if ($at !== false) {
                return $at;
            }
        }

        return null;
    }

    /** Like the kana conversion, one character for one, so that a place in the folded text is the same place in the text. */
    private static function lower(string $text): string
    {
        return mb_convert_case($text, MB_CASE_LOWER_SIMPLE);
    }

    /**
     * As a reader counts them: an emoji with its skin tone is one, and is never cut in two. Not PCRE's
     * \X, which on an older library takes a whole run of such emoji for one.
     *
     * @return list<string>
     */
    private static function characters(string $text): array
    {
        return grapheme_str_split($text) ?: [];
    }
}
