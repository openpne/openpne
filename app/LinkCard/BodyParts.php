<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use App\Support\BodyText;

/**
 * A body cut at its lines that are only a URL, so that a card can stand at each.
 *
 * The HTML is the renderer's own output, cut as a string and never parsed and written again; a paragraph cut at a
 * line break is closed there and opened again (docs/internals/link-cards.md, "Several cards in a long body").
 */
final readonly class BodyParts
{
    /** Whether a line of the source could be only a URL: what spares every other body the second rendering. */
    private const MAY_HAVE_ONE = '/^[^\S\n]*+[<\[]?https?:\/\//miu';

    private const ONLY_A_LINK = '#\A(?:<p>)?\s*<a\s[^>]*?href="(https?://[^"]*)"[^>]*>(https?:[^<]*)(?:<span[^>]*></span>)?</a>\s*(?:</p>)?\z#iu';

    private const SPACES = " \t\r\n";

    private const INLINE = ['a', 'span', 'strong', 'em', 'del', 'code'];

    /**
     * @param  string  $source  the HTML of the body, or its text when it is plain
     * @param  list<array{from: int, to: int, url: string|null, reopens: bool, breaksOff: bool}>  $lines
     */
    private function __construct(private string $source, private bool $isPlain, private array $lines) {}

    public static function of(string $body, BodyFormat $format): self
    {
        $isPlain = $format === BodyFormat::Plain;
        $source = $isPlain ? self::newlines($body) : BodyRenderer::render($body, $format)->toHtml();
        $lines = array_map(
            static fn (array $line): array => ['url' => $line['url'] === null ? null : self::normalized($line['url'], $format)] + $line,
            $isPlain ? self::plainLines($source) : self::htmlLines($source),
        );

        return new self($source, $isPlain, $lines);
    }

    /** @return list<string|null> for each line, the address a card is kept under where the line is only a URL */
    public function lines(): array
    {
        return array_column($this->lines, 'url');
    }

    /**
     * Lines $first to $last as the body draws them, without the breaks at either end, and '' where they hold no words.
     */
    public function text(int $first, int $last): string
    {
        if ($last < $first) {
            return '';
        }
        [$start, $end] = [$this->lines[$first], $this->lines[$last]];
        $text = $this->isPlain ? trim(substr($this->source, $start['from'], $end['to'] - $start['from']), "\n") : $this->withoutBreaks($start['from'], $end['to']);

        return trim($this->isPlain ? $text : str_replace(['<p>', '</p>'], '', $text)) === '' ? '' : ($start['reopens'] ? '<p>' : '').$text.($end['breaksOff'] ? '</p>' : '');
    }

    /** By hand, since a pattern gives up on a run of thousands and would lose the text with it. */
    private function withoutBreaks(int $from, int $to): string
    {
        $breaks = ['<br>', '<br/>', '<br />'];
        do {
            $from += strspn($this->source, self::SPACES, $from, $to - $from);
            $break = array_find($breaks, fn (string $tag): bool => $from + strlen($tag) <= $to && substr_compare($this->source, $tag, $from, strlen($tag)) === 0);
            $from += strlen($break ?? '');
        } while ($break !== null);
        do {
            while ($to > $from && str_contains(self::SPACES, $this->source[$to - 1])) {
                $to--;
            }
            $break = array_find($breaks, fn (string $tag): bool => $to - strlen($tag) >= $from && substr_compare($this->source, $tag, $to - strlen($tag), strlen($tag)) === 0);
            $to -= strlen($break ?? '');
        } while ($break !== null);

        return substr($this->source, $from, $to - $from);
    }

    /** @return list<string> the addresses of the lines that are only a URL, each once and in order */
    public static function urls(string $body, BodyFormat $format): array
    {
        return self::mayHaveOne($body) ? array_values(array_unique(array_filter(self::of($body, $format)->lines()))) : [];
    }

    public static function mayHaveOne(string $body): bool
    {
        return preg_match(self::MAY_HAVE_ONE, self::newlines($body)) === 1;
    }

    /**
     * The address a card is kept under, or null for one this app would never fetch.
     *
     * An OpenPNE 3 body may keep a query's ampersands as `&amp;`, which asks the site for another page
     * (docs/internals/link-cards.md, "Which bodies carry one"). Such a body can be plain as well as op3.
     * The URL match ends before a closing `;`, so the last entity arrives without its own.
     * Markdown is left as its parser read it.
     */
    public static function normalized(string $url, BodyFormat $format): ?string
    {
        return LinkUrl::normalize($format === BodyFormat::Markdown ? $url : (string) preg_replace('/&amp(?:;|\z)/', '&', $url));
    }

    private static function newlines(string $body): string
    {
        return str_replace(["\r\n", "\r"], "\n", $body);
    }

    /** Whether a link's words are its address, whole or shortened as BodyText shows a long one. */
    private static function isItsOwnLabel(string $label, string $href): bool
    {
        [$label, $href] = [rawurldecode($label), rawurldecode($href)];

        return $label === $href || (str_ends_with($label, '...') && str_starts_with($href, substr($label, 0, -3)));
    }

    /** @return list<array{from: int, to: int, url: string|null, reopens: bool, breaksOff: bool}> */
    private static function plainLines(string $body): array
    {
        $lines = [];
        $from = 0;
        foreach (explode("\n", $body) as $text) {
            $written = mb_trim($text);
            $isOnlyUrl = preg_match('/\Ahttps?:/i', $written) === 1 && BodyText::urls($written) === [$written];
            $lines[] = ['from' => $from, 'to' => $from + strlen($text), 'url' => $isOnlyUrl ? $written : null, 'reopens' => false, 'breaksOff' => false];
            $from += strlen($text) + 1;
        }

        return $lines;
    }

    /**
     * Each block at the top, and each line of a paragraph or of text in no block. A list, a quotation, a table and
     * decorated text stay whole.
     *
     * @return list<array{from: int, to: int, url: string|null, reopens: bool, breaksOff: bool}>
     */
    private static function htmlLines(string $html): array
    {
        $lines = [];
        $open = [];
        $from = 0;
        $reopens = false;
        $cut = function (int $to, int $next, bool $inParagraph) use (&$lines, &$from, &$reopens, $html): void {
            $isOnlyUrl = preg_match(self::ONLY_A_LINK, mb_trim(substr($html, $from, $to - $from)), $m) === 1 && self::isItsOwnLabel($m[2], $m[1]);
            $lines[] = ['from' => $from, 'to' => $to, 'url' => $isOnlyUrl ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5) : null, 'reopens' => $reopens, 'breaksOff' => $inParagraph];
            [$from, $reopens] = [$next, $inParagraph];
        };

        preg_match_all('#<(/?)([a-z][a-z0-9]*)(?:\s[^>]*)?>#i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($tags as $tag) {
            $name = strtolower($tag[2][0]);
            $end = $tag[0][1] + strlen($tag[0][0]);
            if ($name === 'br') {
                if ($open === [] || $open === ['p']) {
                    $cut($tag[0][1], $end, $open !== []);
                }
            } elseif ($name === 'hr') {
                if ($open === []) {
                    $cut($end, $end, false);
                }
            } elseif ($tag[1][0] === '') {
                $open[] = $name;
            } else {
                array_pop($open);
                if ($open === [] && ! in_array($name, self::INLINE, true)) {
                    $cut($end, $end, false);
                }
            }
        }
        if ($from < strlen($html)) {
            $cut(strlen($html), strlen($html), false);
        }

        return $lines;
    }
}
