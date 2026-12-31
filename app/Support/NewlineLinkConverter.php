<?php

declare(strict_types=1);

namespace App\Support;

use League\HTMLToMarkdown\Converter\LinkConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * Writes as a newline the `<br>` that LinkConverter puts before a line of a link's text that could start a block, and
 * escapes that start; MarkdownText escapes HTML, so a reader would see the tag.
 */
final class NewlineLinkConverter extends LinkConverter
{
    /** An escaped backtick opens no code span, and a span is passed over: a `<br>` in one is the author's. */
    private const BREAK = '/(?:\\\\[\\\\`]|(`++)(?:.*?(?<!`)\1(?!`))?+)(*SKIP)(*FAIL)|<br>(\h*)(?:(\d+)(?=[.)])|()(?=[#>=|+-]|:-|~{3}|[*_]+(?:\s|\z)))?/s';

    public function convert(ElementInterface $element): string
    {
        $markdown = parent::convert($element);

        return preg_replace_callback(
            self::BREAK,
            static fn (array $match): string => "\n{$match[2]}{$match[3]}".(isset($match[3]) || isset($match[4]) ? '\\' : ''),
            $markdown,
            flags: PREG_UNMATCHED_AS_NULL,
        ) ?? $markdown;
    }
}
