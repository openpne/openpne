<?php

declare(strict_types=1);

namespace App\Support;

final class Utf8
{
    /** The text with each malformed sequence replaced by U+FFFD; mb_scrub alone writes `?`. */
    public static function scrub(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }
}
