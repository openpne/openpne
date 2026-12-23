<?php

declare(strict_types=1);

namespace App\Support;

/** The stretch of a text around the first of its search terms, on one line. */
final class SearchExcerpt
{
    private const LENGTH = 140;

    /** What stays in front of the term, so that it is read in its sentence and within the row's first line. */
    private const LEAD = 12;

    /**
     * A term that only the database's comparison finds leaves the text's beginning.
     *
     * @param  list<string>  $terms
     */
    public static function of(string $text, array $terms): string
    {
        $line = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        $folded = self::fold($line);
        $found = array_filter(array_map(fn (string $term): int|false => mb_strpos($folded, self::fold($term)), $terms), is_int(...));

        // The beginning is kept whenever it already shows the term.
        $first = $found === [] ? 0 : min($found);
        $start = $first <= self::LEAD * 2 ? 0 : $first - self::LEAD;
        $cut = mb_substr($line, $start, self::LENGTH);

        return ($start > 0 ? '…' : '').$cut.($start + self::LENGTH < mb_strlen($line) ? '…' : '');
    }

    /** One character for one character, so that a place in the folded text is the same place in the text. */
    private static function fold(string $text): string
    {
        return mb_convert_case(mb_convert_kana($text, 'KCas'), MB_CASE_LOWER_SIMPLE);
    }
}
