<?php

namespace Tests\Support;

/**
 * Reads single-quoted string literals out of a span of TypeScript source, passing over `//` and
 * block comments so a quote or a closing token inside one is not taken for code.
 */
final class SourceLiterals
{
    /**
     * Reads from $opening's first match to the first $closing outside a comment or single-quoted
     * string; a double-quoted or template string in the span is not recognized.
     *
     * @return list<string>|null
     */
    public static function after(string $source, string $opening, string $closing = ']'): ?array
    {
        if (preg_match($opening, $source, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $body = substr($source, $m[0][1] + strlen($m[0][0]));
        preg_match_all(
            "~//[^\n]*|/\*.*?\*/|'((?:[^'\\\\\n]|\\\\.)*)'|".preg_quote($closing, '~').'~s',
            $body,
            $tokens,
            PREG_SET_ORDER,
        );

        $literals = [];
        foreach ($tokens as $token) {
            if ($token[0] === $closing) {
                break;
            }
            if (isset($token[1])) {
                $literals[] = $token[1];
            }
        }

        return $literals;
    }
}
