<?php

namespace App\Support;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Autolink\EmailAutolinkParser;
use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Inline\DelimitedInterface;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

/**
 * See docs/internals/body-text.md, "Bare URLs".
 */
final class MarkdownUrlLinker
{
    private const PREFIX = '~www\.|(?:https?|ftp)://~i';

    /** Stands in the visible text for a node a URL does not run through (code, image, HTML): parsing turns U+0000 into U+FFFD, so no text holds it, and no URL pattern or ALLOWED_AFTER does. */
    private const STOP = "\0";

    private static ?string $urlRegex = null;

    /** @var list<?string>|null */
    private static ?array $allowedAfter = null;

    private static ?string $mailRegex = null;

    public function __invoke(DocumentParsedEvent $event): void
    {
        $blocks = [];
        foreach ($event->getDocument()->iterator() as $node) {
            if ($node instanceof AbstractBlock && $node->firstChild() !== null && ! $node->firstChild() instanceof AbstractBlock) {
                $blocks[] = $node;
            }
        }

        foreach ($blocks as $block) {
            self::linkBlock($block);
        }
    }

    private static function linkBlock(AbstractBlock $block): void
    {
        /** @var list<array{0: ?Text, 1: string, 2: bool, 3: int, 4: ?string}> $pieces [text node or null for a stop, visible text, inside a link, start, source character before] */
        $pieces = [];
        $visible = '';
        self::collect($block, $pieces, $visible, false);

        $spans = self::spans($visible, $pieces);

        $first = 0;
        foreach ($pieces as [$text, $literal, $inLink, $start]) {
            $end = $start + strlen($literal);
            while (isset($spans[$first]) && $spans[$first][1] <= $start) {
                $first++;
            }
            if ($text === null || $inLink) {
                continue;
            }

            $local = [];
            for ($k = $first; isset($spans[$k]) && $spans[$k][0] < $end; $k++) {
                [$from, $to, $href] = $spans[$k];
                $local[] = [max($from, $start) - $start, min($to, $end) - $start, $href];
            }

            if ($local === [] && ! str_contains($literal, '@')) {
                continue;
            }

            $at = 0;
            foreach ($local as [$from, $to, $href]) {
                self::insertWithMail($text, substr($literal, $at, $from - $at));
                $part = substr($literal, $from, $to - $from);
                $text->insertBefore($href === null ? new Text($part) : new Link($href, $part));
                $at = $to;
            }
            self::insertWithMail($text, substr($literal, $at));
            $text->detach();
        }
    }

    /**
     * Emphasis, strikethrough and link labels are read through, so a URL is found in the text a reader
     * sees; any other inline ends it.
     *
     * @param  list<array{0: ?Text, 1: string, 2: bool, 3: int, 4: ?string}>  $pieces
     */
    private static function collect(Node $parent, array &$pieces, string &$visible, bool $inLink): void
    {
        $before = null;
        for ($child = $parent->firstChild(); $child !== null; $before = $child, $child = $child->next()) {
            if ($child instanceof DelimitedInterface || $child instanceof Link) {
                self::collect($child, $pieces, $visible, $inLink || $child instanceof Link);

                continue;
            }

            $piece = match (true) {
                $child instanceof Text => [$child, $child->getLiteral(), $inLink, strlen($visible), self::sourceBefore($parent, $before)],
                $child instanceof Newline => [null, "\n", true, strlen($visible), null],
                default => [null, self::STOP, true, strlen($visible), null],
            };
            $pieces[] = $piece;
            $visible .= $piece[1];
        }
    }

    /**
     * League's own rules over the visible text, then a URL is linked only when it lies inside one text
     * node outside a link: one that a node edge splits would otherwise link the part before the edge,
     * an address the member did not write (docs/internals/body-text.md, "Bare URLs").
     *
     * @param  list<array{0: ?Text, 1: string, 2: bool, 3: int, 4: ?string}>  $pieces
     * @return list<array{0: int, 1: int, 2: ?string}> [start, end, href or null for text no mail is read in]
     */
    private static function spans(string $visible, array $pieces): array
    {
        if (preg_match_all(self::PREFIX, $visible, $prefixes, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }

        $previousAt = [];
        foreach ($pieces as [$text, , , $start, $before]) {
            if ($text !== null) {
                $previousAt[$start] = $before;
            }
        }

        $spans = [];
        $piece = 0;
        $cursor = 0;
        $shortenedEnd = 0;
        foreach ($prefixes[0] as [, $at]) {
            // A URL starting inside a shortened range is not linked, so it costs no match to the end of the text.
            if ($at < $cursor || $at < $shortenedEnd) {
                continue;
            }

            $previous = array_key_exists($at, $previousAt) ? $previousAt[$at] : ($at === 0 ? null : $visible[$at - 1]);
            if (! in_array($previous, self::allowedAfter(), true)) {
                continue;
            }

            $result = preg_match(self::urlRegex(), $visible, $match, 0, $at);
            // As league does when PCRE gives up: later URLs in the block would hit the same limit.
            if ($result === false) {
                break;
            }
            if ($result !== 1) {
                continue;
            }

            $url = self::trimTrailing($match[0]);
            if (preg_match('/[^\x00-\x7F]/', $url, $nonAscii, PREG_OFFSET_CAPTURE) === 1) {
                $shortenedEnd = $at + strlen($url);
                $cutAt = $nonAscii[0][1];
                $authorityEnd = self::authorityEnd($url);
                if (self::pointsElsewhere($url, $cutAt, $authorityEnd)) {
                    $spans[] = [$at, $at + $authorityEnd, null];
                    $cursor = $at + $authorityEnd;

                    continue;
                }
                $url = self::trimTrailing(substr($url, 0, $cutAt));
            }

            $end = $at + strlen($url);
            while (isset($pieces[$piece + 1]) && $pieces[$piece + 1][3] <= $at) {
                $piece++;
            }
            [$text, $literal, $inLink, $from] = $pieces[$piece];
            $inOneText = $text !== null && ! $inLink && $end <= $from + strlen($literal);
            $spans[] = [$at, $end, $inOneText ? (str_starts_with($url, 'www.') ? 'http://'.$url : $url) : null];
            $cursor = $end;
        }

        return $spans;
    }

    /** The source character before a text node's first character, read from the node before it. */
    private static function sourceBefore(Node $parent, ?Node $before): ?string
    {
        if ($before === null) {
            return $parent instanceof DelimitedInterface ? substr($parent->getOpeningDelimiter(), -1) : null;
        }

        return match (true) {
            $before instanceof DelimitedInterface => substr($before->getClosingDelimiter(), -1),
            $before instanceof Code => '`',
            $before instanceof Link, $before instanceof Image => ')',
            $before instanceof Newline => "\n",
            $before instanceof HtmlInline => '>',
            $before instanceof Text => mb_substr($before->getLiteral(), -1, null, 'UTF-8'),
            default => self::STOP,
        };
    }

    /** EmailAutolinkParser's rules over text no URL claimed, so a mail address is never read out of a URL. */
    private static function insertWithMail(Text $text, string $part): void
    {
        $from = 0;
        $offset = 0;
        while ($part !== '' && preg_match(self::mailRegex(), $part, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$mail, $at] = $match[0];
            $offset = $at + 1;
            if (in_array(substr($mail, -1), ['-', '_'], true)) {
                continue;
            }

            $mail = str_ends_with($mail, '.') ? substr($mail, 0, -1) : $mail;
            if ($at > $from) {
                $text->insertBefore(new Text(substr($part, $from, $at - $from)));
            }
            $text->insertBefore(new Link('mailto:'.$mail, $mail));
            $from = $offset = $at + strlen($mail);
        }

        if ($from < strlen($part)) {
            $text->insertBefore(new Text(substr($part, $from)));
        }
    }

    /** League's UrlAutolinkParser::REGEX, a private constant of a final class read by reflection (pinned by test). */
    private static function urlRegex(): string
    {
        return self::$urlRegex ??= sprintf((string) (new \ReflectionClassConstant(UrlAutolinkParser::class, 'REGEX'))->getValue(), 'http|https|ftp');
    }

    /**
     * League's UrlAutolinkParser::ALLOWED_AFTER, read as urlRegex() is.
     *
     * @return list<?string>
     */
    private static function allowedAfter(): array
    {
        /** @var list<?string> */
        return self::$allowedAfter ??= (new \ReflectionClassConstant(UrlAutolinkParser::class, 'ALLOWED_AFTER'))->getValue();
    }

    /** League's EmailAutolinkParser::REGEX, read as urlRegex() is, with its "where the last match ended" anchor at the start only. */
    private static function mailRegex(): string
    {
        return self::$mailRegex ??= '/'.str_replace('\G', '^', (string) (new \ReflectionClassConstant(EmailAutolinkParser::class, 'REGEX'))->getValue()).'/';
    }

    private static function authorityStart(string $url): int
    {
        return str_starts_with(strtolower($url), 'www.') ? 0 : (int) strpos($url, '://') + 3;
    }

    private static function authorityEnd(string $url): int
    {
        $start = self::authorityStart($url);

        return $start + strcspn($url, '/?#', $start);
    }

    /**
     * A cut in the userinfo, after anything but a letter or digit, or before a port that
     * has a path after it would link a host or port the member did not write; the cut kept ends in a
     * character trimming leaves alone.
     */
    private static function pointsElsewhere(string $url, int $cutAt, int $authorityEnd): bool
    {
        if ($cutAt >= $authorityEnd) {
            return false;
        }

        $start = self::authorityStart($url);
        $at = strrpos(substr($url, $start, $authorityEnd - $start), '@');
        $hostStart = $at === false ? $start : $start + $at + 1;

        return $cutAt <= $hostStart
            || preg_match('/[A-Za-z0-9]/', $url[$cutAt - 1]) !== 1
            || ($authorityEnd < strlen($url) && preg_match('/:\d+$/D', substr($url, $cutAt, $authorityEnd - $cutAt)) === 1);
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
