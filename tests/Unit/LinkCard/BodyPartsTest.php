<?php

declare(strict_types=1);

namespace Tests\Unit\LinkCard;

use App\LinkCard\BodyParts;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BodyPartsTest extends TestCase
{
    /**
     * @return array<string, array{BodyFormat, string, list<string>, list<string>}>
     */
    public static function bodies(): array
    {
        $one = 'https://one.example/a';
        $two = 'https://two.example/b?x=1&y=2';

        return [
            'plain' => [BodyFormat::Plain, "Before\n\n{$one}\n\nBetween {$two} words\n{$two}\r\nAfter", ['Before', $one, "Between {$two} words", $two, 'After'], [$one, $two]],
            'plain, spaces around it' => [BodyFormat::Plain, "a\n \u{3000}{$one} \u{3000}\nb", ['a', $one, 'b'], [$one]],
            'plain, only a url' => [BodyFormat::Plain, $one, [$one], [$one]],
            'plain, text touching it' => [BodyFormat::Plain, "{$one}。\n「{$two}」", ["{$one}。 「{$two}」"], []],
            'plain, two on a line' => [BodyFormat::Plain, "{$one} {$two}", ["{$one} {$two}"], []],
            'plain, a port no fetch goes to' => [BodyFormat::Plain, "a\nhttp://one.example:8080/\nb", ['a http://one.example:8080/ b'], []],
            'plain, the entities of an old body' => [BodyFormat::Plain, 'https://two.example/b?x=1&amp;y=2', ['https://two.example/b?x=1&amp;y=2'], [$two]],
            'markdown, a paragraph of its own' => [BodyFormat::Markdown, "# Title\n\nBefore\n\n{$one}\n\n- {$two}\n\n---\n\nAfter", ['Title Before', $one, "{$two} After"], [$one]],
            'markdown, a line within a paragraph' => [BodyFormat::Markdown, "Before **bold**\n{$one}\nAfter\n{$two}", ['Before bold', $one, 'After', $two], [$one, $two]],
            'markdown, in angle brackets' => [BodyFormat::Markdown, "a\n\n<{$one}>\n\nb", ['a', $one, 'b'], [$one]],
            'markdown, a link on words, code and a quotation' => [BodyFormat::Markdown, "[words]({$one})\n\n    {$one}\n\n```\n{$one}\n```\n\n> {$one}", ["words {$one} {$one} {$one}"], []],
            'op3' => [BodyFormat::Op3, "<op:b>Before</op:b>\n{$one}\n<op:color code=\"#ff0000\">red\n{$two}\n</op:color>\nAfter", ['Before', $one, "red {$two} After"], [$one]],
            'markup typed into a body' => [BodyFormat::Op3, "<p>\n{$one}\n</p><br>\n<script>", ['<p>', $one, '</p><br> <script>'], [$one]],
        ];
    }

    /**
     * @param  list<string>  $texts
     * @param  list<string>  $urls
     */
    #[DataProvider('bodies')]
    public function test_a_body_is_cut_at_its_lines_that_are_only_a_url(BodyFormat $format, string $body, array $texts, array $urls): void
    {
        $parts = $this->parts($body, $format);

        $read = static fn (string $html): string => trim((string) preg_replace('/\s+/u', ' ', $format === BodyFormat::Plain ? $html : html_entity_decode(strip_tags(preg_replace('/<(br|\/p|\/h1|\/li|\/pre|hr)\b[^>]*>/', ' ', $html) ?? ''), ENT_QUOTES | ENT_HTML5)));
        $this->assertSame($texts, array_map($read, $parts));
        $this->assertSame($urls, BodyParts::urls($body, $format));
    }

    /** What a browser is given is the renderer's own markup, balanced in every part. */
    public function test_a_paragraph_cut_at_a_line_break_is_closed_and_opened_again(): void
    {
        $parts = $this->parts("One **two**\nhttps://one.example/\nthree\nfour", BodyFormat::Markdown);

        $this->assertSame('<p>One <strong>two</strong></p>', $parts[0]);
        $this->assertStringStartsWith('<p><a href="https://one.example/"', $parts[1]);
        $this->assertStringEndsWith('</a></p>', $parts[1]);
        $this->assertSame("<p>three<br />\nfour</p>", $parts[2]);
    }

    public function test_every_tag_a_part_opens_is_closed_in_it(): void
    {
        $lines = ['words', '**bold**', 'https://one.example/', '- item', '> said', '```', '<op:b>', '</op:b>', '', '| a | b |', '|---|---|', '***', '[x](https://two.example)', '<https://two.example>', '1. one', '    code', '# head', '<b>raw</b>'];
        mt_srand(54);

        for ($i = 0; $i < 400; $i++) {
            $body = implode("\n", array_map(static fn (): string => $lines[mt_rand(0, count($lines) - 1)], range(1, mt_rand(1, 12))));
            foreach ([BodyFormat::Markdown, BodyFormat::Op3] as $format) {
                $parts = $this->parts($body, $format);
                foreach ($parts as $part) {
                    preg_match_all('#<(/?)([a-z0-9]+)[^>]*>#', $part, $tags, PREG_SET_ORDER);
                    $open = [];
                    foreach ($tags as [, $closes, $name]) {
                        if ($closes === '/') {
                            $this->assertSame($name, array_pop($open), $body);
                        } elseif (! in_array($name, ['br', 'hr'], true)) {
                            $open[] = $name;
                        }
                    }
                    $this->assertSame([], $open, $body);
                }
                // Nothing of the words is lost.
                $words = static fn (string $html): string => (string) preg_replace('/\s+/', '', strip_tags($html));
                $this->assertSame($words(BodyRenderer::render($body, $format)->toHtml()), $words(implode('', $parts)), $body);
            }
        }
    }

    public function test_a_line_of_plain_text_may_be_a_tag(): void
    {
        $this->assertSame(['<p>', 'https://one.example/', '</p>'], $this->parts("<p>\nhttps://one.example/\n</p>", BodyFormat::Plain));
    }

    public function test_a_link_on_words_that_begin_as_an_address_is_no_line_of_its_own(): void
    {
        $long = 'https://one.example/'.str_repeat('a', 90).'?x=1&y=%E3%81%82';
        $urls = static fn (string $body): array => BodyParts::urls($body, BodyFormat::Markdown);

        $this->assertSame([], $urls('[https://one.example/ read this](https://one.example/)'));
        $this->assertSame([], $urls('[https://two.example/](https://one.example/)'));
        $this->assertSame([$long], $urls($long));
        $this->assertSame([$long], $urls("<{$long}>"));
        $this->assertSame([$long], BodyParts::urls($long, BodyFormat::Op3));
    }

    public function test_an_indent_of_an_ideographic_space_is_no_word(): void
    {
        foreach (BodyFormat::cases() as $format) {
            $this->assertSame(['https://one.example/', 'https://two.example/'], BodyParts::urls("\u{3000}https://one.example/\n\nhttps://two.example/\u{3000}", $format), $format->value);
        }
    }

    public function test_a_run_of_thousands_of_breaks_or_spaces_loses_no_words(): void
    {
        foreach ([str_repeat("\n", 20000), str_repeat(' ', 20000), "\n    code".str_repeat(' ', 20000)."x\n"] as $run) {
            foreach (BodyFormat::cases() as $format) {
                $text = implode('', $this->parts("Start{$run}\nhttps://one.example/\n{$run}middle{$run}end", $format));
                foreach (['Start', 'middle', 'end'] as $word) {
                    $this->assertStringContainsString($word, $text, $format->value);
                }
            }
        }
    }

    /** @return list<string> the body cut at every line that is only a URL */
    private function parts(string $body, BodyFormat $format): array
    {
        $cut = BodyParts::of($body, $format);
        $parts = [];
        $from = 0;
        foreach ($cut->lines() as $at => $url) {
            if ($url !== null) {
                array_push($parts, $cut->text($from, $at - 1), $cut->text($at, $at));
                $from = $at + 1;
            }
        }
        $parts[] = $cut->text($from, count($cut->lines()) - 1);

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }
}
