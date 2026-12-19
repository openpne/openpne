<?php

namespace App\Support;

use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * league's URL autolink, ended before its first non-ASCII character, or left as text when that cut
 * would point at another host (docs/internals/body-text.md, "Bare URLs").
 */
final class AsciiUrlAutolinkParser implements InlineParserInterface
{
    private readonly UrlAutolinkParser $inner;

    /** @var \WeakReference<Cursor>|null */
    private ?\WeakReference $shortenedCursor = null;

    /** A URL starting before this byte of the shortened cursor's line is not autolinked, so a line costs one scan per URL rather than one per character. */
    private int $shortenedEnd = 0;

    public function __construct()
    {
        $this->inner = new UrlAutolinkParser;
    }

    public function getMatchDefinition(): InlineParserMatch
    {
        return $this->inner->getMatchDefinition();
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        if ($this->shortenedCursor?->get() === $cursor && $cursor->getBytePosition() < $this->shortenedEnd) {
            return false;
        }

        $state = $cursor->saveState();
        $start = $cursor->getBytePosition();
        if (! $this->inner->parse($inlineContext)) {
            return false;
        }

        // league appends exactly one Link whose only child holds the text it consumed (pinned by test).
        $link = $inlineContext->getContainer()->lastChild();
        assert($link instanceof Link && $link->firstChild() instanceof Text);
        $label = $link->firstChild()->getLiteral();
        if (preg_match('/[^\x00-\x7F]/', $label, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return true;
        }

        $this->shortenedCursor = \WeakReference::create($cursor);
        $this->shortenedEnd = $start + strlen($label);
        $link->detach();
        $cursor->restoreState($state);

        $cutAt = $m[0][1];
        $authorityEnd = self::authorityEnd($label);
        $cut = self::trimTrailing(substr($label, 0, $cutAt));

        if (self::pointsElsewhere($label, $cutAt, $authorityEnd) || preg_match('~^(?:[a-z]+://|www\.)[^./?#]~i', $cut) !== 1) {
            $text = substr($label, 0, $authorityEnd);
            $cursor->advanceBy(mb_strlen($text, 'UTF-8'));
            $inlineContext->getContainer()->appendChild(new Text($text));

            return true;
        }

        $cursor->advanceBy(strlen($cut));
        $inlineContext->getContainer()->appendChild(new Link(str_starts_with($cut, 'www.') ? 'http://'.$cut : $cut, $cut));

        return true;
    }

    private static function authorityStart(string $label): int
    {
        return str_starts_with(strtolower($label), 'www.') ? 0 : (int) strpos($label, '://') + 3;
    }

    private static function authorityEnd(string $label): int
    {
        $start = self::authorityStart($label);

        return $start + strcspn($label, '/?#', $start);
    }

    /**
     * A cut inside the userinfo, at the start of a host label, or one that parts a port from the path
     * after it, would link a host or port the member did not write.
     */
    private static function pointsElsewhere(string $label, int $cutAt, int $authorityEnd): bool
    {
        if ($cutAt >= $authorityEnd) {
            return false;
        }

        $start = self::authorityStart($label);
        $at = strrpos(substr($label, $start, $authorityEnd - $start), '@');
        $hostStart = $at === false ? $start : $start + $at + 1;

        return $cutAt <= $hostStart
            || $label[$cutAt - 1] === '.'
            || ($authorityEnd < strlen($label) && preg_match('/:\d+$/D', substr($label, $cutAt, $authorityEnd - $cutAt)) === 1);
    }

    /** UrlAutolinkParser::parse()'s trailing rules, in its order, once each (pinned by test against league). */
    private static function trimTrailing(string $url): string
    {
        $url = rtrim($url, '?!.,:*_~');

        if (str_ends_with($url, ';') && preg_match('/&[A-Za-z0-9]++;$/D', $url, $m, PREG_OFFSET_CAPTURE) === 1 && $m[0][1] > 0) {
            $url = substr($url, 0, $m[0][1]);
        }

        if (str_ends_with($url, ')') && ($diff = substr_count($url, ')') - substr_count($url, '(')) > 0) {
            $url = substr($url, 0, -$diff);
        }

        return $url;
    }
}
