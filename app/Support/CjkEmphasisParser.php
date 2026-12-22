<?php

declare(strict_types=1);

namespace App\Support;

use League\CommonMark\Delimiter\Delimiter;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;
use League\CommonMark\Util\RegexHelper;

/**
 * Lets `**` and `~~` count beside Japanese where CommonMark, which expects a space around a word, reads them as text: `これは**「重要」**です` (docs/internals/body-text.md, "Emphasis beside Japanese").
 * The editor reads the same marks, in resources/js/components/compose/emphasis-delimiters.ts.
 */
final class CjkEmphasisParser implements InlineParserInterface
{
    private const CJK = '/^[\x{1100}-\x{11FF}\x{2E80}-\x{9FFF}\x{A960}-\x{A97F}\x{AC00}-\x{D7FF}\x{F900}-\x{FAFF}\x{FE30}-\x{FE4F}\x{FF00}-\x{FFEF}\x{1B000}-\x{1B16F}\x{20000}-\x{3FFFF}]/u';

    private const NEVER_STARTS_BOLD = '/^[\p{Pe}、。，．､｡：；,.:;]/u';

    private const NEVER_ENDS_BOLD = '/^[\p{Ps}\p{Pi}]/u';

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::oneOf('*', '~');
    }

    /** Leaves every run that CommonMark's own rule settles the same way to league. */
    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $character = $inlineContext->getFullMatch();
        $length = 1;
        while ($cursor->peek($length) === $character) {
            $length++;
        }
        if ($length < 2) {
            return false;
        }

        $before = $cursor->peek(-1) ?? "\n";
        $after = $cursor->peek($length) ?? "\n";

        if (preg_match(self::CJK, $before) !== 1 && preg_match(self::CJK, $after) !== 1) {
            return false;
        }

        $beforeSpace = preg_match(RegexHelper::REGEX_UNICODE_WHITESPACE_CHAR, $before) === 1;
        $afterSpace = preg_match(RegexHelper::REGEX_UNICODE_WHITESPACE_CHAR, $after) === 1;
        $beforePunctuation = preg_match(RegexHelper::REGEX_PUNCTUATION, $before) === 1;
        $afterPunctuation = preg_match(RegexHelper::REGEX_PUNCTUATION, $after) === 1;

        $canOpen = ! $afterSpace && (! $afterPunctuation || $beforeSpace || $beforePunctuation);
        $canClose = ! $beforeSpace && (! $beforePunctuation || $afterSpace || $afterPunctuation);
        $opensHere = ! $canOpen && $afterPunctuation && preg_match(self::NEVER_STARTS_BOLD, $after) !== 1;
        $closesHere = ! $canClose && $beforePunctuation && preg_match(self::NEVER_ENDS_BOLD, $before) !== 1;
        if (! $opensHere && ! $closesHere) {
            return false;
        }

        $cursor->advanceBy($length);
        $node = new Text(str_repeat($character, $length), ['delim' => true]);
        $inlineContext->getContainer()->appendChild($node);
        $inlineContext->getDelimiterStack()->push(
            new Delimiter($character, $length, $node, $canOpen || $opensHere, $canClose || $closesHere, $cursor->getPosition()),
        );

        return true;
    }
}
