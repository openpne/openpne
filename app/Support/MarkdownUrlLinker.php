<?php

namespace App\Support;

use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Autolink\EmailAutolinkParser;
use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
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

    /** The ASCII characters a URL's path, query or fragment holds but `[` and `]`, where the pattern stops in a path. */
    private const URL_ASCII = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~!$&\'()*+,;=:@/?#%';

    /** Stands in the visible text for a node a URL does not run through (code, image, HTML): parsing turns U+0000 into U+FFFD, so no text holds it, and no URL pattern does. */
    private const STOP = "\0";

    private static ?string $urlRegex = null;

    private static ?string $asciiUrlRegex = null;

    private static ?string $mailRegex = null;

    private static ?string $mailAtRegex = null;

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
     * League's URL pattern over the visible text, then a URL is linked only when it lies inside one text
     * node outside a link: one that a node edge splits would otherwise link the part before the edge,
     * an address the member did not write (docs/internals/body-text.md, "Bare URLs").
     *
     * @param  list<array{0: ?Text, 1: string, 2: bool, 3: int, 4: bool}>  $pieces
     * @return list<array{0: int, 1: int, 2: ?string}> [start, end, href or null for text no mail is read in]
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

        $mails = [];
        foreach ($pieces as [$text, $literal, $inLink, $start]) {
            if ($text !== null && ! $inLink && str_contains($literal, '@')) {
                foreach (self::mails($literal) as [$mail, $mailAt]) {
                    $mails[] = [$start + $mailAt, $start + $mailAt + strlen($mail)];
                }
            }
        }

        $spans = [];
        $mail = 0;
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

            // A mail address is read first, so a URL does not start inside one (docs/internals/body-text.md, "Bare URLs").
            while (isset($mails[$mail]) && $mails[$mail][1] <= $at) {
                $mail++;
            }
            if (isset($mails[$mail]) && $mails[$mail][0] <= $at) {
                continue;
            }

            // Markup before a URL does not count, as a reader does not see it (docs/internals/body-text.md, "Bare URLs").
            if (! isset($afterNode[$at]) && (preg_match('/^[A-Za-z0-9_]$/', $visible[$at - 1]) === 1
                || (strcasecmp($prefix, 'www.') === 0 && preg_match(UrlRangeTextParser::WWW_NOT_AFTER, ord($visible[$at - 1]) < 0x80 ? $visible[$at - 1] : substr($visible, max(0, $at - 3), 3)) === 1))) {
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
            // One copy of the run serves every prefix in it, as league's anchored pattern looks at nothing before its offset.
            $result = $pathCut
                ? preg_match(self::asciiUrlRegex(), $run, $match, 0, $at - $runStart)
                : preg_match(self::urlRegex(), $visible, $match, 0, $at);
            // As league does when PCRE gives up: later URLs in the block would hit the same limit.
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
            $spans[] = [$at, $end, $inOneText ? (str_starts_with($url, 'www.') ? 'http://'.$url : $url) : null];
            $cursor = $end;
        }

        return $spans;
    }

    /** Mail addresses in text no URL claimed, so a mail address is never read out of a URL that was read; a prefix not read as a URL claims nothing. */
    private static function insertWithMail(Text $text, string $part): void
    {
        $from = 0;
        foreach (self::mails($part) as [$mail, $at]) {
            if ($at > $from) {
                $text->insertBefore(new Text(substr($part, $from, $at - $from)));
            }
            $text->insertBefore(new Link('mailto:'.$mail, $mail));
            $from = $at + strlen($mail);
        }

        if ($from < strlen($part)) {
            $text->insertBefore(new Text(substr($part, $from)));
        }
    }

    /** League's UrlAutolinkParser::REGEX, a private constant of a final class read by reflection (pinned by test). */
    public static function urlRegex(): string
    {
        return self::$urlRegex ??= sprintf((string) (new \ReflectionClassConstant(UrlAutolinkParser::class, 'REGEX'))->getValue(), 'http|https|ftp');
    }

    /** urlRegex() without `u`, for an ASCII run alone, where it matches the same and PHP does not check the run's UTF-8 again at each offset. */
    private static function asciiUrlRegex(): string
    {
        return self::$asciiUrlRegex ??= (string) preg_replace('/u(?=[A-Za-z]*$)/', '', self::urlRegex());
    }

    /**
     * EmailAutolinkParser's rules over $text.
     *
     * @return list<array{0: string, 1: int}> [address, offset]
     */
    private static function mails(string $text): array
    {
        $mails = [];
        $offset = 0;
        while ($text !== '' && preg_match(self::mailRegex(), $text, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$mail, $at] = $match[0];
            $offset = $at + 1;
            if (in_array(substr($mail, -1), ['-', '_'], true)) {
                continue;
            }

            $mail = str_ends_with($mail, '.') ? substr($mail, 0, -1) : $mail;
            $mails[] = [$mail, $at];
            $offset = $at + strlen($mail);
        }

        return $mails;
    }

    /** The length of the address mails() would read starting at $at in $text, whatever is before it, or 0. */
    public static function mailLengthAt(string $text, int $at): int
    {
        self::$mailAtRegex ??= '/'.substr(self::mailRegex(), strpos(self::mailRegex(), '))') + 2).'A';
        if (preg_match(self::$mailAtRegex, $text, $match, 0, $at) !== 1 || in_array(substr($match[0], -1), ['-', '_'], true)) {
            return 0;
        }

        return strlen($match[0]) - (str_ends_with($match[0], '.') ? 1 : 0);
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
