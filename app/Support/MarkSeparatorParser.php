<?php

declare(strict_types=1);

namespace App\Support;

use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Drops the separator the editor writes between a letter and an emphasis mark that would otherwise read as text: its `&` and `;` have done their work once league has looked at the characters beside the mark (docs/internals/body-text.md, "Emphasis beside Japanese").
 */
final class MarkSeparatorParser implements InlineParserInterface
{
    /** A word joiner, so a reader that does not know it shows nothing either. MARK_SEPARATOR in resources/js/components/compose/emphasis-delimiters.ts is the same. */
    public const SEPARATOR = '&#8288;';

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::string(self::SEPARATOR);
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $inlineContext->getCursor()->advanceBy(strlen(self::SEPARATOR));

        return true;
    }
}
