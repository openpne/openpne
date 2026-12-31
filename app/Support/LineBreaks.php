<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A browser submits a textarea's line breaks as CRLF, but counts and points into its text with LF. Made LF before a
 * length is measured, a text is as long as its author saw it, and a mention stands where the picker put it.
 */
final class LineBreaks
{
    public static function toLf(string $text): string
    {
        return strtr($text, ["\r\n" => "\n", "\r" => "\n"]);
    }
}
