<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use App\Support\MarkdownText;
use App\Upgrade\Runner\Op3PolicyMarkdown;
use Tests\TestCase;

/**
 * The OpenPNE 3 policy body → Markdown rewrite, asserted on what the reader ends up seeing: the
 * converted source is run back through MarkdownText, the renderer the pages use.
 */
class Op3PolicyMarkdownTest extends TestCase
{
    public function test_plain_text_keeps_its_line_breaks(): void
    {
        // OpenPNE 3 printed nl2br(...), and MarkdownText renders a soft break as <br>.
        $html = $this->render("第1条(適用)\n本規約は、当SNSの利用に関し適用されます。");

        $this->assertStringContainsString("第1条(適用)<br />\n本規約は、当SNSの利用に関し適用されます。", $html);
    }

    public function test_markdown_punctuation_in_plain_text_stays_literal(): void
    {
        $html = $this->render("# 見出しではない\n- 箇条書きではない\n*注意* _強調_ [括弧]\n> 引用ではない\n1. 一号");

        $this->assertStringNotContainsString('<h1>', $html);
        $this->assertStringNotContainsString('<ul>', $html);
        $this->assertStringNotContainsString('<ol>', $html);
        $this->assertStringNotContainsString('<em>', $html);
        $this->assertStringNotContainsString('<blockquote>', $html);
        $this->assertStringContainsString('# 見出しではない', $html);
        $this->assertStringContainsString('- 箇条書きではない', $html);
        $this->assertStringContainsString('*注意* _強調_ [括弧]', $html);
        $this->assertStringContainsString('&gt; 引用ではない', $html);
        // The escape sits on the '.', so no stray backslash reaches the reader.
        $this->assertStringContainsString('1. 一号', $html);
        $this->assertStringNotContainsString('\\', $html);
    }

    public function test_a_line_of_equals_does_not_become_a_heading(): void
    {
        $html = $this->render("規約\n====");

        $this->assertStringNotContainsString('<h1>', $html);
        // The sanitizer numeric-encodes the '=' characters, so read the text as a reader would.
        $this->assertStringContainsString('====', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function test_a_line_of_colons_and_hyphens_does_not_become_a_table(): void
    {
        $html = $this->render("第1条\n:-:\n会員は | 規約に従う");

        $this->assertStringNotContainsString('<table>', $html);
        $this->assertStringContainsString('規約に従う', $html);
    }

    public function test_a_run_of_breaks_inside_bold_text_shows_no_tag(): void
    {
        $html = $this->render('<b>会員の参加<br><br>本文</b>');

        $this->assertStringNotContainsString('&lt;br', $html);
        $this->assertStringContainsString('会員の参加', $html);
        $this->assertStringContainsString('本文', $html);
    }

    public function test_code_the_library_would_keep_as_html_shows_no_tag(): void
    {
        $html = $this->render('<p>参加費*500円*は<code>2*3</code>、<b><code> a_b*c </code></b>、~<code>x`y~~</code>、https://example.com/<code>`z</code></p>');

        $this->assertStringNotContainsString('&lt;code', $html);
        $this->assertStringNotContainsString('&amp;#', $html);
        foreach (['2*3', ' a_b*c ', 'x`y~~', '`z'] as $code) {
            $this->assertStringContainsString("<code>{$code}</code>", html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
    }

    public function test_a_code_block_and_a_link_the_library_would_keep_as_html_show_no_tag(): void
    {
        $html = $this->render("<pre>書き方:\n```\n&lt;b&gt;</pre><p><a href=\"https://example.com/\">申込<br>1. 番号<br><code>&lt;br&gt;</code></a></p>");

        $this->assertStringContainsString('<pre><code>書き方:', $html);
        $this->assertDoesNotMatchRegularExpression('~&lt;/?(?:pre|code|wbr)~', $html);
        $this->assertMatchesRegularExpression('~<a href="https://example.com/"[^>]*>申込<br ?/?>\s*1\. 番号<br ?/?>\s*<code>&lt;br&gt;</code>~', $html);
    }

    public function test_blocks_inside_a_link_stay_one_link(): void
    {
        $html = $this->render('<a href="https://example.com/"><p>お知らせ</p><ul><li>会場</li><li>時間</li></ul><hr></a>');

        $this->assertSame(1, substr_count($html, '<a '));
        $this->assertStringNotContainsString('](', $html);
        $this->assertStringNotContainsString('&lt;', $html);
        $this->assertStringNotContainsString('<li>', $html);
    }

    public function test_a_code_tag_written_out_in_a_pre_stays_as_written(): void
    {
        $html = $this->render('<pre>囲み方: <code>&lt;code&gt;a &amp;amp; b&lt;/code&gt;</code></pre>');

        $this->assertStringContainsString('囲み方: <code>a &amp; b</code>', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function test_html_markup_survives_as_markdown(): void
    {
        $html = $this->render("<h2>第1条</h2>\n<p>本規約は…</p>\n<ul><li>ひとつめ</li><li>ふたつめ</li></ul>\n<a href=\"https://example.test\">サイト</a>");

        $this->assertStringContainsString('<h2>第1条</h2>', $html);
        $this->assertStringContainsString('<li>ひとつめ</li>', $html);
        $this->assertStringContainsString('href="https://example.test"', $html);
        $this->assertStringNotContainsString('&lt;h2&gt;', $html);
    }

    /** A backtick or a pipe in the HTML body is text under OpenPNE 3, not a code span or a table. */
    public function test_code_and_table_punctuation_in_html_stays_literal(): void
    {
        $html = $this->render('<p>コマンド `ls` を実行 | 備考</p>');

        $this->assertStringNotContainsString('<code>', $html);
        $this->assertStringContainsString('`ls` を実行 | 備考', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function test_script_and_style_are_dropped(): void
    {
        $html = $this->render("<p>本文</p>\n<script>alert(1)</script><style>body{}</style>");

        $this->assertStringContainsString('本文', $html);
        $this->assertStringNotContainsString('alert(1)', $html);
        $this->assertStringNotContainsString('body{}', $html);
    }

    public function test_urls_become_links(): void
    {
        // A documented departure from OpenPNE 3 (which linked nothing here): MarkdownText autolinks,
        // and escaping the colon / dots to prevent it would leave `https\://` in the operator's editor.
        $this->assertStringContainsString(
            '<a href="https://example.test/terms"',
            $this->render('詳しくは https://example.test/terms をご覧ください。'),
        );
        $this->assertStringNotContainsString('<a', $this->render('詳しくは www.example.test をご覧ください。'));
    }

    public function test_an_email_address_survives_as_text(): void
    {
        $html = $this->render('お問い合わせは info@example.test まで。');

        $this->assertStringNotContainsString('href="mailto:', $html);
        $this->assertStringContainsString('info', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $this->assertStringContainsString('@example.test', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public function test_an_empty_body_is_left_alone(): void
    {
        $this->assertSame('', Op3PolicyMarkdown::convert(''));
        $this->assertSame("\n", Op3PolicyMarkdown::convert("\n"));
    }

    private function render(string $op3): string
    {
        return MarkdownText::render(Op3PolicyMarkdown::convert($op3))->toHtml();
    }
}
