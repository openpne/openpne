<?php

declare(strict_types=1);

namespace App\Support;

use League\HTMLToMarkdown\Converter\HardBreakConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * Writes every `<br>` as a newline. The library keeps some inside bold and italic text as HTML,
 * which MarkdownText escapes, so a reader would see the tag.
 */
final class NewlineBreakConverter extends HardBreakConverter
{
    public function convert(ElementInterface $element): string
    {
        $markdown = parent::convert($element);

        return $markdown === '<br>' ? "\n" : $markdown;
    }
}
