<?php

namespace App\Support;

use League\CommonMark\Event\DocumentParsedEvent;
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
    private const PREFIX = '~(?:https?|ftp)://~i';

    /** The ASCII characters a URL's path, query or fragment holds but `[` and `]`, where the pattern stops in a path. */
    private const URL_ASCII = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&\'()*+,;=:@/?#%';

    /**
     * UrlAutolinkParser::REGEX as of league/commonmark 2.10.12, itself adapted from Symfony's UrlValidator
     * (NOTICE). Held here since a league release may split or loosen its private copy, which would move the
     * links in bodies already saved; editor-extensions.ts mirrors it.
     */
    private const URL = '~
        (
            # Must start with a supported scheme + auth, or "www"
            (?:
                (?:https?|ftp)://                                                                                # protocol
                (?:(?:(?:[\_\.\pL\pN-]++|%[0-9A-Fa-f]{2})++:)?((?:[\_\.\pL\pN-]++|%[0-9A-Fa-f]{2})++)@)? # basic auth
            |www\.)
            (?:
                (?:
                    (?:xn--[a-z0-9-]++\.)*+xn--[a-z0-9-]++            # a domain name using punycode
                        |
                    (?:[\pL\pN\pS\pM\-\_]++\.){1,127}[\pL\pN\pM]++    # a multi-level domain name; total length must be 253 bytes or less
                        |
                    [a-z0-9\-\_]++                                    # a single-level domain name
                )\.?
                    |                                                 # or
                \d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}                    # an IP address
                    |                                                 # or
                \[
                    (?:(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){6})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:::(?:(?:(?:[0-9a-f]{1,4})):){5})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){4})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,1}(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){3})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,2}(?:(?:[0-9a-f]{1,4})))?::(?:(?:(?:[0-9a-f]{1,4})):){2})(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,3}(?:(?:[0-9a-f]{1,4})))?::(?:(?:[0-9a-f]{1,4})):)(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,4}(?:(?:[0-9a-f]{1,4})))?::)(?:(?:(?:(?:(?:[0-9a-f]{1,4})):(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9]))\.){3}(?:(?:25[0-5]|(?:[1-9]|1[0-9]|2[0-4])?[0-9])))))))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,5}(?:(?:[0-9a-f]{1,4})))?::)(?:(?:[0-9a-f]{1,4})))|(?:(?:(?:(?:(?:(?:[0-9a-f]{1,4})):){0,6}(?:(?:[0-9a-f]{1,4})))?::))))
                \]  # an IPv6 address
            )
            (?::[0-9]++)?                                                         # a port (optional)
            (?:/ (?:[\pL\pN\-._\~!$&\'()*+,;=:@/]++|%[0-9A-Fa-f]{2})*+ )?+       # a path
            (?:\? (?:[\pL\pN\-._\~!$&\'\[\]()*+,;=:@/?]++|%[0-9A-Fa-f]{2})*+ )?+ # a query (optional)
            (?:\# (?:[\pL\pN\-._\~!$&\'()*+,;=:@/?]++|%[0-9A-Fa-f]{2})*+ )?+     # a fragment (optional)
        )~ixuA';

    /** Stands in the visible text for a node a URL does not run through (code, image, HTML): parsing turns U+0000 into U+FFFD, so no text holds it, and no URL pattern does. */
    private const STOP = "\0";

    private static ?string $asciiUrlRegex = null;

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
        /** @var list<array{0: ?Text, 1: string, 2: bool, 3: int, 4: bool}> $pieces [text node or null for a stop, visible text, inside a link, start, after a node rather than text] */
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

            if ($local === []) {
                continue;
            }

            $at = 0;
            foreach ($local as [$from, $to, $href]) {
                if ($from > $at) {
                    $text->insertBefore(new Text(substr($literal, $at, $from - $at)));
                }
                $part = substr($literal, $from, $to - $from);
                $text->insertBefore($href === null ? new Text($part) : new Link($href, $part));
                $at = $to;
            }
            if ($at < strlen($literal)) {
                $text->insertBefore(new Text(substr($literal, $at)));
            }
            $text->detach();
        }
    }

    /**
     * Emphasis, strikethrough and link labels are read through, so a URL is found in the text a reader
     * sees; any other inline ends it.
     *
     * @param  list<array{0: ?Text, 1: string, 2: bool, 3: int, 4: bool}>  $pieces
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
                $child instanceof Text => [$child, $child->getLiteral(), $inLink, strlen($visible), ! $before instanceof Text],
                $child instanceof Newline => [null, "\n", true, strlen($visible), false],
                default => [null, self::STOP, true, strlen($visible), false],
            };
            $pieces[] = $piece;
            $visible .= $piece[1];
        }
    }

    /**
     * The URL pattern over the visible text, then a URL is linked only when it lies inside one text
     * node outside a link: one that a node edge splits would otherwise link the part before the edge,
     * an address the member did not write (docs/internals/body-text.md, "Bare URLs").
     *
     * @param  list<array{0: ?Text, 1: string, 2: bool, 3: int, 4: bool}>  $pieces
     * @return list<array{0: int, 1: int, 2: ?string}> [start, end, href or null for text]
     */
    private static function spans(string $visible, array $pieces): array
    {
        if (preg_match_all(self::PREFIX, $visible, $prefixes, PREG_OFFSET_CAPTURE) < 1) {
            return [];
        }
        // PHP marks a string as valid UTF-8 only after a `u` match from offset 0, so without this each match from an offset checks the rest of the text again.
        preg_match('/^/u', $visible);

        $afterNode = [];
        foreach ($pieces as [$text, , , $start, $node]) {
            if ($text !== null && $node) {
                $afterNode[$start] = true;
            }
        }

        $spans = [];
        $piece = 0;
        $cursor = 0;
        $readEnd = 0;
        $stop = 0;
        $runStart = 0;
        $run = '';
        $lastSeparator = -1;
        foreach ($prefixes[0] as [$prefix, $at]) {
            // A URL inside one read whole is not read again, so a run of them costs one match.
            if ($at < $cursor || $at + strlen($prefix) <= $readEnd) {
                continue;
            }

            // Markup before a URL does not count, as a reader does not see it (docs/internals/body-text.md, "Bare URLs").
            if (! isset($afterNode[$at]) && preg_match('/^[A-Za-z0-9_]$/', $visible[$at - 1]) === 1) {
                continue;
            }

            if ($at >= $stop) {
                $stop = $at + strspn($visible, self::URL_ASCII, $at);
                $runStart = $at;
                $run = substr($visible, $at, $stop - $at);
                $lastSeparator = max(array_map(fn (string $c): int => ($i = strrpos($run, $c)) === false ? -1 : $runStart + $i, ['/', '?', '#']));
            }
            $authorityStart = $at + strlen($prefix);
            // A URL is cut at its first non-ASCII character, so the pattern reads only up to it unless the cut falls in the authority.
            $pathCut = $stop < strlen($visible) && ord($visible[$stop]) >= 0x80 && $lastSeparator >= $authorityStart;
            // One copy of the run serves every prefix in it, as the anchored pattern looks at nothing before its offset.
            $result = $pathCut
                ? preg_match(self::asciiUrlRegex(), $run, $match, 0, $at - $runStart)
                : preg_match(self::URL, $visible, $match, 0, $at);
            // When PCRE gives up, later URLs in the block would hit the same limit.
            if ($result === false) {
                break;
            }
            if ($result !== 1) {
                continue;
            }

            $url = self::trimTrailing($match[0]);
            if (preg_match('/[^\x00-\x7F]/', $url, $nonAscii, PREG_OFFSET_CAPTURE) === 1) {
                $readEnd = $at + strlen($match[0]);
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
            $spans[] = [$at, $end, $inOneText ? $url : null];
            $cursor = $end;
        }

        return $spans;
    }

    public static function urlRegex(): string
    {
        return self::URL;
    }

    /** URL without `u`, for an ASCII run alone, where it matches the same and PHP does not check the run's UTF-8 again at each offset. */
    private static function asciiUrlRegex(): string
    {
        return self::$asciiUrlRegex ??= (string) preg_replace('/u(?=[A-Za-z]*$)/', '', self::URL);
    }

    private static function authorityStart(string $url): int
    {
        return (int) strpos($url, '://') + 3;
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

    /** GFM's trailing rules in one pass: punctuation, then an entity, then unmatched closing parentheses. */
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
