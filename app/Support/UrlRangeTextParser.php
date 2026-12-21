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
    /** What `www.` does not start after: a character that joins it to a longer host, URL or mail address, U+3002, U+FF0E and U+FF61 being read as `.` in a host name, as in the editor's `urlRangeMayStart()`. */
    public const WWW_NOT_AFTER = '/^[A-Za-z0-9\-.@\/?#=&%+。．｡]$/u';

    /** @var \WeakReference<Cursor>|null */
    private ?\WeakReference $cursor = null;

    private int $end = 0;

    /** Where the run of mail-address characters that the last `www.` was in ends, and where its mail address ends (0 for none): every `www.` in that run shares both. */
    private int $localEnd = 0;

    private int $mailEnd = 0;

    private static ?string $regex = null;

    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::regex('(?:https?|ftp):\/\/|www\.|[_~]');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $at = $cursor->getBytePosition();
        $sameCursor = $this->cursor?->get() === $cursor;
        $inRange = $sameCursor && $at < $this->end;
        $character = $cursor->getCurrentCharacter();

        if ($character !== '_' && $character !== '~') {
            if (! $inRange && self::mayStart($inlineContext->getFullMatch(), $cursor->peek(-1))) {
                $this->cursor = \WeakReference::create($cursor);
                $this->end = $at + $this->length($cursor->getLine(), $at, $sameCursor);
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

    /** MarkdownUrlLinker::urlRegex() stopped in a path, query or fragment where a range ends (`*`, `[`, `]`, `~~`), so it reads no further than a range needs (pinned by test). */
    private static function regex(): string
    {
        return self::$regex ??= str_replace(
            ["\\~!$&'\\[\\]()*+", "\\~!$&'()*+", ']++|%[0-9A-Fa-f]{2})*+'],
            ["!$&'()+", "!$&'()+", ']++|\\~(?!\\~)|%[0-9A-Fa-f]{2})*+'],
            MarkdownUrlLinker::urlRegex(),
        );
    }

    private static function mayStart(string $prefix, ?string $before): bool
    {
        if ($before === null) {
            return true;
        }

        return strcasecmp($prefix, 'www.') === 0
            ? preg_match(self::WWW_NOT_AFTER, $before) !== 1
            : preg_match('/^[A-Za-z]$/', $before) !== 1;
    }

    /** A mail address starting at $at, which is read before a URL, or league's URL pattern from $at, ended before the first `*`, `` ` ``, `~~`, `[` or `]` and without GFM's trailing punctuation. */
    private function length(string $line, int $at, bool $sameCursor): int
    {
        if (strcasecmp(substr($line, $at, 4), 'www.') === 0) {
            if (! $sameCursor || $at >= $this->localEnd) {
                $this->localEnd = $at + strspn($line, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789.-_+', $at);
                $mail = ($line[$this->localEnd] ?? '') === '@' ? MarkdownUrlLinker::mailLengthAt($line, $at) : 0;
                $this->mailEnd = $mail > 0 ? $at + $mail : 0;
            }
            if ($this->mailEnd > 0) {
                return $this->mailEnd - $at;
            }
        }
        if (! $sameCursor) {
            // PHP marks a string as valid UTF-8 only after a `u` match from offset 0, so without this each match from an offset checks the rest of the line again.
            preg_match('/^/u', $line);
        }
        if (preg_match(self::regex(), $line, $match, 0, $at) !== 1) {
            return 0;
        }

        $url = $match[0];
        $url = substr($url, 0, strcspn($url, '*[]`'));
        $twoTildes = strpos($url, '~~');

        return strlen(rtrim($twoTildes === false ? $url : substr($url, 0, $twoTildes), '?!.,:*_~'));
    }
}
