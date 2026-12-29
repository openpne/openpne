<?php

declare(strict_types=1);

namespace App\Support;

use League\CommonMark\Delimiter\DelimiterInterface;
use League\CommonMark\Delimiter\Processor\CacheableDelimiterProcessorInterface;
use League\CommonMark\Extension\Strikethrough\StrikethroughDelimiterProcessor;
use League\CommonMark\Node\Inline\AbstractStringContainer;

/**
 * League's strikethrough without its TransparentDelimiterProcessorInterface, which pairs the signs in
 * `参加費*~500円*（税込）` as emphasis (docs/internals/body-text.md, "Emphasis beside Japanese").
 */
final class StrikethroughDelimiters implements CacheableDelimiterProcessorInterface
{
    private readonly StrikethroughDelimiterProcessor $league;

    public function __construct()
    {
        $this->league = new StrikethroughDelimiterProcessor;
    }

    public function getOpeningCharacter(): string
    {
        return $this->league->getOpeningCharacter();
    }

    public function getClosingCharacter(): string
    {
        return $this->league->getClosingCharacter();
    }

    public function getMinLength(): int
    {
        return $this->league->getMinLength();
    }

    public function getDelimiterUse(DelimiterInterface $opener, DelimiterInterface $closer): int
    {
        return $this->league->getDelimiterUse($opener, $closer);
    }

    public function process(AbstractStringContainer $opener, AbstractStringContainer $closer, int $delimiterUse): void
    {
        $this->league->process($opener, $closer, $delimiterUse);
    }

    public function getCacheKey(DelimiterInterface $closer): string
    {
        return $this->league->getCacheKey($closer);
    }
}
