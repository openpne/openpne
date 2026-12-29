<?php

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Pins the Markdown body pipeline: CommonMark + a GitHub-flavoured subset, then a
 * symfony/html-sanitizer allowlist belt. The XSS cases assert the two layers together — raw HTML is
 * escaped, unsafe links are dropped, and nothing outside the allowlist survives.
 */
class MarkdownTextTest extends TestCase
{
    private function render(string $markdown): string
    {
        return MarkdownText::render($markdown)->toHtml();
    }

    public function test_renders_headings(): void
    {
        $this->assertStringContainsString('<h1>Hi</h1>', $this->render('# Hi'));
        $this->assertStringContainsString('<h3>Sub</h3>', $this->render('### Sub'));
    }

    public function test_renders_bold_italic_and_strikethrough(): void
    {
        $html = $this->render('**b** *i* ~~s~~');

        $this->assertStringContainsString('<strong>b</strong>', $html);
        $this->assertStringContainsString('<em>i</em>', $html);
        $this->assertStringContainsString('<del>s</del>', $html);
    }

    public function test_renders_a_bulleted_list(): void
    {
        $html = $this->render("- one\n- two");

        $this->assertStringContainsString('<ul>', $html);
        $this->assertStringContainsString('<li>one</li>', $html);
        $this->assertStringContainsString('<li>two</li>', $html);
    }

    public function test_renders_a_table(): void
    {
        $html = $this->render("| a | b |\n|---|---|\n| 1 | 2 |");

        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<th>a</th>', $html);
        $this->assertStringContainsString('<td>1</td>', $html);
    }

    public function test_soft_break_becomes_a_line_break(): void
    {
        // renderer.soft_break = "<br>\n": a single newline reads as a line break (plaintext-like).
        $this->assertStringContainsString('<br', $this->render("a\nb"));
    }

    public function test_autolinks_a_bare_url_but_not_a_www_host(): void
    {
        $html = $this->render('see http://example.com and www.foo.org');

        $this->assertStringContainsString('href="http://example.com"', $html);
        $this->assertStringContainsString('and www.foo.org</p>', $html);
        // The sanitizer forces a hardened rel + a new tab on every link to another site.
        $this->assertStringContainsString('rel="noopener noreferrer nofollow"', $html);
        $this->assertStringContainsString('target="_blank"', $html);
    }

    public function test_a_link_to_another_site_says_it_opens_a_new_tab(): void
    {
        $html = $this->render('[x](https://example.org/x) and <https://example.org/y?a=1&b=2>');

        $this->assertStringContainsString('>x<span class="sr-only" data-new-tab-notice="新しいタブで開く"></span></a>', $html);
        $this->assertStringContainsString('b&#61;2<span class="sr-only" data-new-tab-notice="新しいタブで開く"></span></a>', $html);
    }

    public function test_a_link_to_this_site_opens_in_place(): void
    {
        // Passes only if the post-pass read the sanitizer's anchor shape: a drift there leaves the
        // forced target on, which this asserts against.
        config(['app.url' => 'https://sns.example.test']);

        $html = $this->render('[me](https://sns.example.test/diary/1) or https://sns.example.test/topics/2');

        $this->assertStringContainsString('<a href="https://sns.example.test/diary/1">me</a>', $html);
        $this->assertStringContainsString('<a href="https://sns.example.test/topics/2">https://sns.example.test/topics/2</a>', $html);
        $this->assertStringNotContainsString('_blank', $html);
        $this->assertStringNotContainsString('sr-only', $html);
    }

    public function test_raw_script_is_escaped_to_text(): void
    {
        $html = $this->render('<script>alert(1)</script>');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_raw_img_with_event_handler_is_escaped(): void
    {
        $html = $this->render('<img src=x onerror=alert(1)>');

        $this->assertStringNotContainsString('<img', $html);
        // The whole tag became inert text; no live onerror attribute remains.
        $this->assertStringNotContainsString('onerror=alert', $html);
    }

    public function test_event_handler_attribute_attempt_is_neutralized(): void
    {
        $html = $this->render('<div onclick="alert(1)">x</div>');

        $this->assertStringNotContainsString('<div', $html);
        $this->assertStringNotContainsString('onclick="', $html);
    }

    public function test_javascript_scheme_link_is_not_linked(): void
    {
        $html = $this->render('[click](javascript:alert(1))');

        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function test_data_scheme_link_is_not_linked(): void
    {
        $html = $this->render('[click](data:text/html,<script>alert(1)</script>)');

        $this->assertStringNotContainsString('data:text/html', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function test_deep_nesting_is_bounded(): void
    {
        // max_nesting_level = 20 caps a blockquote bomb; the parser must not recurse per input level.
        $html = $this->render(str_repeat('> ', 200).'deep');

        $this->assertLessThanOrEqual(20, substr_count($html, '<blockquote>'));
    }

    public function test_sanitizer_strips_a_disallowed_attribute_and_forces_link_hardening(): void
    {
        // CommonMark emits <a href title>; only the sanitizer drops the title and forces rel/target
        // (kept on a link to another site), so this passes only if the sanitizer belt ran.
        $html = $this->render('[x](http://e.com "a title")');

        $this->assertStringContainsString('href="http://e.com"', $html);
        $this->assertStringNotContainsString('title=', $html);
        $this->assertStringContainsString('rel="noopener noreferrer nofollow"', $html);
        $this->assertStringContainsString('target="_blank"', $html);
    }

    public function test_image_renders_as_escaped_alt_text_not_an_img_tag(): void
    {
        $html = $this->render('![alt <b>x</b>](http://e.com/a.png)');

        $this->assertStringNotContainsString('<img', $html);
        // The alt text survives, escaped — a plain tag-drop would have deleted it with the <img>.
        $this->assertStringContainsString('alt &lt;b&gt;x&lt;/b&gt;', $html);
    }

    public function test_long_body_is_not_truncated_by_the_sanitizer(): void
    {
        // The sanitizer's default 20_000-byte input cap is disabled; a long body keeps its tail.
        $html = $this->render(str_repeat('a', 25000).' MARKEREND');

        $this->assertStringContainsString('MARKEREND', $html);
    }

    public function test_excerpt_strips_tags_before_decoding_entities(): void
    {
        // Decoding entities before strip_tags would let it eat the user's literal <b> along with the
        // real <strong>.
        $this->assertSame('bold <b>x</b>', MarkdownText::excerpt('**bold** <b>x</b>'));
    }

    public function test_excerpt_decodes_entities(): void
    {
        $this->assertSame('A & B', MarkdownText::excerpt('A & B'));
    }

    public function test_excerpt_collapses_whitespace_runs_to_single_spaces(): void
    {
        $this->assertSame('First Second third', MarkdownText::excerpt("First\n\nSecond   third"));
    }

    public function test_excerpt_is_cut_to_display_width_108(): void
    {
        $this->assertSame(str_repeat('a', 108), MarkdownText::excerpt(str_repeat('a', 200)));
    }

    public function test_excerpt_reads_only_the_head_of_a_long_body(): void
    {
        $body = "[label][r]\n\n".str_repeat("filler line\n", 500)."\n[r]: https://example.com/";

        $this->assertStringStartsWith('[label][r] filler line', MarkdownText::excerpt($body));
    }

    public function test_excerpt_head_drops_the_line_that_crosses_the_cut(): void
    {
        // Images render as empty alt text, so the second line is the only visible text before the cut.
        $body = str_repeat('![](u)', 600)."\n前半の文。\n*切れる強調 ".str_repeat('い', 400).'*';

        $this->assertSame('前半の文。', MarkdownText::excerpt($body));
    }

    #[DataProvider('lineEndings')]
    public function test_excerpt_head_prefers_a_blank_line_so_a_paragraph_is_not_split(string $eol, string $blank): void
    {
        $body = str_repeat('![](u)', 400).$eol.$eol.'前半の文。'.$eol.$blank.$eol.'**太字の段落'.$eol.str_repeat(str_repeat('い', 100).$eol, 10).'**';

        $this->assertSame('前半の文。', MarkdownText::excerpt($body));
    }

    /** @return array<string, array{string, string}> */
    public static function lineEndings(): array
    {
        return ['LF' => ["\n", ''], 'CRLF' => ["\r\n", ''], 'whitespace-only line' => ["\n", " \t"]];
    }

    public function test_excerpt_head_without_a_late_line_break_is_cut_on_a_character_boundary(): void
    {
        // 4,032 bytes of empty images, then the cut lands one byte into the 22nd 'あ'.
        $body = str_repeat('![](u)', 672).str_repeat('あ', 100);

        $this->assertSame(str_repeat('あ', 21), MarkdownText::excerpt($body));
    }

    public function test_excerpt_head_keeps_a_long_line_after_an_early_line_break(): void
    {
        $body = "タイトル\n".str_repeat('あ', 1500);

        $this->assertSame(mb_strimwidth('タイトル '.str_repeat('あ', 60), 0, 108, ''), MarkdownText::excerpt($body));
    }

    public function test_excerpt_of_a_long_ordinary_body(): void
    {
        $body = "# 見出し\n\n本文の**最初**の段落。\n\n".str_repeat("- 項目\n", 2000);

        $this->assertSame(mb_strimwidth('見出し 本文の最初の段落。'.str_repeat(' 項目', 60), 0, 108, ''), MarkdownText::excerpt($body));
    }

    public function test_emphasis_past_the_delimiter_cap_renders_as_text(): void
    {
        $this->assertSame(5000, substr_count($this->render(str_repeat('*a* ', 5000)), '<em>a</em>'));

        $html = $this->render(str_repeat('*a* ', 5001));
        $this->assertSame(5000, substr_count($html, '<em>a</em>'));
        $this->assertStringEndsWith('*a*</p>', trim($html));

        $this->assertSame(5000, substr_count(MarkdownText::renderOperator(str_repeat('*a* ', 5001))->toHtml(), '<em>a</em>'));
    }

    public function test_the_delimiter_cap_counts_characters_not_runs(): void
    {
        $this->assertSame(2500, substr_count($this->render(str_repeat('**a** ', 2501)), '<strong>a</strong>'));
    }

    public function test_asterisks_written_as_signs_beside_a_tilde_stay_on_the_page(): void
    {
        $this->assertSame('<p>参加費*~500円*（税込）</p>', trim($this->render('参加費*~500円*（税込）')));
        $this->assertSame('<p>定価*<del>1000円</del>*税別</p>', trim($this->render('定価*~~1000円~~*税別')));
    }
}
