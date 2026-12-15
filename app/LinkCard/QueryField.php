<?php

declare(strict_types=1);

namespace App\LinkCard;

/**
 * A field read from a URL in a body. Not parse_str: past max_input_vars it warns, and the warning
 * fails the page that renders the body.
 */
final class QueryField
{
    /** The last value of a plain `name=` field, or null when the query has none. */
    public static function last(string $query, string $name): ?string
    {
        $value = null;

        foreach (explode('&', $query) as $pair) {
            [$key, $raw] = array_pad(explode('=', $pair, 2), 2, '');

            if (urldecode($key) === $name) {
                $value = urldecode($raw);
            }
        }

        return $value;
    }
}
