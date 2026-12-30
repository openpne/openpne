<?php

declare(strict_types=1);

namespace App\Support;

use League\HTMLToMarkdown\Converter\PreformattedConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * Fences the code block that PreformattedConverter writes as HTML where a line of it is only backticks, for parsers
 * that end a block there; MarkdownText escapes HTML, so a reader would see the tags.
 */
final class FencedPreConverter extends PreformattedConverter
{
    public function convert(ElementInterface $element): string
    {
        $markdown = parent::convert($element);

        if (preg_match('~^(?:<wbr>)?<pre><code(?: class="language-([\w-]+)")?>(.*)</code></pre>\s*\z~s', $markdown, $kept) !== 1) {
            return $markdown;
        }

        $code = html_entity_decode($kept[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        preg_match_all('/`+/', $code, $runs);
        $fence = str_repeat('`', max([2, ...array_map(strlen(...), $runs[0])]) + 1);

        return "{$fence}{$kept[1]}\n{$code}".(str_ends_with($code, "\n") ? '' : "\n")."{$fence}\n\n";
    }
}
