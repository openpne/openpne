<?php

declare(strict_types=1);

namespace App\Support;

use League\HTMLToMarkdown\Converter\EmphasisConverter;
use League\HTMLToMarkdown\ElementInterface;

/**
 * Writes the line breaks the library keeps as `<br>` inside bold and italic text as newlines:
 * MarkdownText escapes HTML, so a reader would see the tag. A blank line would end the emphasis,
 * so its line holds a no-break space.
 */
final class EmphasisLineBreaks extends EmphasisConverter
{
    public function convert(ElementInterface $element): string
    {
        $markdown = parent::convert($element);

        // A code span is matched first and kept, as `<br>` in it is text.
        return preg_replace_callback(
            '~(?<!`)(`++)(?:.*?[^`])??\1(?!`)|\h*+(<br>\s*+)(<br>\s*+)*+~s',
            fn (array $match): string => ($match[2] ?? '') === ''
                ? $match[0]
                : (isset($match[3]) ? "\n&nbsp;\n" : "\n"),
            $markdown,
        ) ?? $markdown;
    }
}
