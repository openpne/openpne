<?php

namespace App\Support;

use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * Reads `_` and `~` inside a URL's range as text, so they cannot pair with a mark outside it.
 * The range and where one may start match the editor's `urlRange` extension, so opening a body in the editor reads it as the server does (docs/internals/body-text.md, "Bare URLs").
 */
final class UrlRangeTextParser implements InlineParserInterface
{
    /** What `www.` does not start after: a character that joins it to a longer host, URL or mail address, as in the editor's `urlRangeMayStart()`. */
    public const WWW_NOT_AFTER = '/^[A-Za-z0-9\-.@\/?#=&%+]$/';

    /** @var \WeakReference<Cursor>|null */
    private ?\WeakReference $cursor = null;

    private int $end = 0;

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('(?:https?|ftp):\/\/|www\.|[_~]');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $at = $cursor->getBytePosition();
        $inRange = $this->cursor?->get() === $cursor && $at < $this->end;
        $character = $cursor->getCurrentCharacter();

        if ($character !== '_' && $character !== '~') {
            if (! $inRange && self::mayStart($inlineContext->getFullMatch(), $cursor->peek(-1), $cursor->getLine(), $at)) {
                $this->cursor = \WeakReference::create($cursor);
                $this->end = $at + self::length($cursor->getLine(), $at);
            }

            return false;
        }

        if (! $inRange) {
            return false;
        }

        $run = strspn($cursor->getLine(), $character, $at, $this->end - $at);
        $cursor->advanceBy($run);
        $inlineContext->getContainer()->appendChild(new Text(str_repeat($character, $run)));

        return true;
    }

    private static function mayStart(string $prefix, ?string $before, string $line, int $at): bool
    {
        if (strcasecmp($prefix, 'www.') !== 0) {
            return $before === null || preg_match('/^[A-Za-z]$/', $before) !== 1;
        }

        return ($before === null || preg_match(self::WWW_NOT_AFTER, $before) !== 1) && ! MarkdownUrlLinker::mailStartsAt($line, $at);
    }

    /** League's URL pattern from $at, ended before the first `*`, `` ` ``, `~~`, `[` or `]` and without GFM's trailing punctuation. */
    private static function length(string $line, int $at): int
    {
        if (preg_match(MarkdownUrlLinker::urlRegex(), $line, $match, 0, $at) !== 1) {
            return 0;
        }

        $url = $match[0];
        $url = substr($url, 0, strcspn($url, '*[]`'));
        $twoTildes = strpos($url, '~~');

        return strlen(rtrim($twoTildes === false ? $url : substr($url, 0, $twoTildes), '?!.,:*_~'));
    }
}
