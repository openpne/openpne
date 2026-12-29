<?php

declare(strict_types=1);

namespace App\Support;

use League\HTMLToMarkdown\Converter\CodeConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * Writes every inline `<code>` as a code span. The library keeps some as HTML for parsers that pass
 * HTML through; MarkdownText escapes it, so a reader would see the tag.
 */
final class SpanCodeConverter extends CodeConverter
{
    public function convert(ElementInterface $element): string
    {
        $markdown = parent::convert($element);

        if (preg_match('~^( ?)<code>(.*)</code>\z~s', $markdown, $kept) !== 1) {
            return $markdown;
        }

        return $kept[1].self::span(html_entity_decode($kept[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    private static function span(string $code): string
    {
        preg_match_all('/`+/', $code, $runs);
        $fence = str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
        // CommonMark takes one space off each side where both sides have one, so a backtick at an edge stays apart from the fence.
        $pad = preg_match('/^`|`\z|^ .*[^ ].* \z/s', $code) === 1 ? ' ' : '';

        return $fence.$pad.$code.$pad.$fence;
    }
}
