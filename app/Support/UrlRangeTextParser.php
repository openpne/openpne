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
    /** @var \WeakReference<Cursor>|null */
    private ?\WeakReference $cursor = null;

    private int $end = 0;

    private static ?string $regex = null;

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('(?:https?|ftp):\/\/|[_~]');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $at = $cursor->getBytePosition();
        $inRange = $this->cursor?->get() === $cursor && $at < $this->end;
        $character = $cursor->getCurrentCharacter();

        if ($character !== '_' && $character !== '~') {
            if (! $inRange && preg_match('/^[A-Za-z]$/', $cursor->peek(-1) ?? '') !== 1) {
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

    /** MarkdownUrlLinker::urlRegex() stopped in a path, query or fragment where a range ends (`*`, `[`, `]`, `~~`), so it does not read a path, query or fragment past where a range is cut (pinned by test). */
    private static function regex(): string
    {
        return self::$regex ??= str_replace(
            ["\\~!$&'\\[\\]()*+", "\\~!$&'()*+", ']++|%[0-9A-Fa-f]{2})*+'],
            ["!$&'()+", "!$&'()+", ']++|\\~(?!\\~)|%[0-9A-Fa-f]{2})*+'],
            MarkdownUrlLinker::urlRegex(),
        );
    }

    /** League's URL pattern from $at, ended before the first `*`, `` ` ``, `~~`, `[` or `]` and without GFM's trailing punctuation. */
    private static function length(string $line, int $at): int
    {
        if (preg_match(self::regex(), $line, $match, 0, $at) !== 1) {
            return 0;
        }

        $url = $match[0];
        $url = substr($url, 0, strcspn($url, '*[]`'));
        $twoTildes = strpos($url, '~~');

        return strlen(rtrim($twoTildes === false ? $url : substr($url, 0, $twoTildes), '?!.,:*_~'));
    }
}
