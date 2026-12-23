<?php

namespace Tests\Unit\Support;

use App\Support\BodyText;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Tests\TestCase;

class BodyTextTest extends TestCase
{
    public function test_plain_text_is_html_escaped(): void
    {
        $html = (string) BodyText::render('<script>alert(1)</script>');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_newlines_become_br(): void
    {
        $this->assertStringContainsString('a<br', (string) BodyText::render("a\nb"));
    }

    public function test_http_url_is_linked_with_safe_rel(): void
    {
        $html = (string) BodyText::render('see https://example.com/x here');

        $this->assertStringContainsString(
            '<a href="https://example.com/x" target="_blank" rel="noopener noreferrer nofollow">https://example.com/x<span class="sr-only" data-new-tab-notice="新しいタブで開く"></span></a>',
            $html,
        );
    }

    public function test_a_url_of_this_site_opens_in_place(): void
    {
        config(['app.url' => 'https://sns.example.test']);

        $html = (string) BodyText::render('see http://sns.example.test/diary/1 here');

        $this->assertStringContainsString('<a href="http://sns.example.test/diary/1">http://sns.example.test/diary/1</a>', $html);
    }

    public function test_a_bare_www_host_stays_text(): void
    {
        $this->assertSame('go to www.example.com now', (string) BodyText::render('go to www.example.com now'));
    }

    public function test_trailing_punctuation_stays_outside_the_link(): void
    {
        $html = (string) BodyText::render('visit https://example.com.');

        $this->assertStringContainsString('href="https://example.com"', $html);
        $this->assertStringContainsString('</a>.', $html);
    }

    public function test_query_ampersand_is_escaped_in_output(): void
    {
        $html = (string) BodyText::render('https://example.com/?a=1&b=2');

        $this->assertStringContainsString('href="https://example.com/?a=1&amp;b=2"', $html);
        $this->assertStringNotContainsString('&b=2"', $html); // a raw & would be unsafe
    }

    public function test_a_crafted_url_cannot_break_out_of_the_anchor(): void
    {
        // The match stops at the double quote, so the injection survives only as escaped text.
        $html = (string) BodyText::render('http://evil.com/"onmouseover="alert(1)');

        $this->assertStringContainsString('href="http://evil.com/"', $html);
        $this->assertStringNotContainsString('onmouseover="alert(1)"', $html);
        $this->assertStringContainsString('&quot;onmouseover=', $html);
    }

    public function test_non_http_schemes_are_not_linked(): void
    {
        $html = (string) BodyText::render('javascript:alert(1)');

        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringContainsString('javascript:alert(1)', $html); // plain escaped text
    }

    public function test_long_url_text_is_truncated_but_the_href_is_full(): void
    {
        $url = 'https://example.com/'.str_repeat('a', 80);

        $html = (string) BodyText::render($url);

        $this->assertStringContainsString('href="'.$url.'"', $html); // full href
        $this->assertStringContainsString('...<span class="sr-only" ', $html); // truncated visible text
    }

    public function test_null_renders_nothing(): void
    {
        $this->assertSame('', (string) BodyText::render(null));
    }

    /**
     * Shared with resources/js/lib/linkify.test.ts: keep both tables identical.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function urlCutCases(): array
    {
        return [
            'hiragana after the url' => ['https://youtu.be/dQw4w9WgXcQです', ['https://youtu.be/dQw4w9WgXcQ']],
            'japanese right after the host' => ['https://example.comです', ['https://example.com']],
            'kanji after the url' => ['https://example.com/a参照', ['https://example.com/a']],
            'full-width period' => ['https://example.com/a。次', ['https://example.com/a']],
            'full-width comma' => ['https://example.com/a、次', ['https://example.com/a']],
            'full-width parentheses' => ['（https://example.com/a）', ['https://example.com/a']],
            'corner brackets' => ['「https://example.com/a」', ['https://example.com/a']],
            'japanese right before the url' => ['こちらhttps://example.com/a', ['https://example.com/a']],
            'ascii letter right before the url' => ['xhttps://example.com/a', []],
            'query and fragment' => ['https://example.com/a?q=1&b=2#frag', ['https://example.com/a?q=1&b=2#frag']],
            'percent-encoded japanese path' => ['https://ja.wikipedia.org/wiki/%E6%97%A5%E6%9C%AC%E8%AA%9E', ['https://ja.wikipedia.org/wiki/%E6%97%A5%E6%9C%AC%E8%AA%9E']],
            'decoded japanese path stops at it' => ['https://ja.wikipedia.org/wiki/日本語', ['https://ja.wikipedia.org/wiki/']],
            'internationalized host is not linked' => ['https://例え.jp/a', []],
            'a domain later in the sentence' => ['https://example.comです。詳しくはexample.jp', ['https://example.com']],
            'japanese then a dot and ascii' => ['https://example.comを見て.NETを学ぶ', ['https://example.com']],
            'a file name later in the sentence' => ['https://nodejs.orgからNode.js 20を', ['https://nodejs.org']],
            'two www hosts joined by japanese' => ['www.a.jpとwww.b.jp', []],
            'closing parenthesis' => ['(https://example.com/a)', ['https://example.com/a']],
            'closing bracket' => ['[https://example.com/a]', ['https://example.com/a']],
            'trailing question and exclamation marks' => ['https://example.com/a?! https://example.com/b,', ['https://example.com/a', 'https://example.com/b']],
            'upper-case www' => ['WWW.EXAMPLE.COM/a', []],
            'localhost with a port' => ['https://localhost:8080/x', ['https://localhost:8080/x']],
            'ip address with a port' => ['https://192.168.0.1:8080/x', ['https://192.168.0.1:8080/x']],
            'punycode host' => ['https://xn--r8jz45g.jp/a', ['https://xn--r8jz45g.jp/a']],
            'www with japanese after' => ['www.example.comです', []],
            'trailing ascii punctuation' => ['https://example.com/a.', ['https://example.com/a']],
            'ascii outside the OpenPNE 3 set kept' => ['https://web.archive.org/web/*/example.com', ['https://web.archive.org/web/*/example.com']],
            'apostrophe kept' => ["https://en.wikipedia.org/wiki/Schindler's_List", ["https://en.wikipedia.org/wiki/Schindler's_List"]],
            'brackets and pipe kept' => ['https://example.com/s?f[t]=1|2', ['https://example.com/s?f[t]=1|2']],
            'upper-case scheme' => ['HTTPS://EXAMPLE.COM/A', ['HTTPS://EXAMPLE.COM/A']],
            'host label in japanese after www' => ['https://www.例え.jp/', []],
            'japanese host after a user name' => ['https://user@日本.jp', []],
            'japanese host after a user name and password' => ['https://user:pass@日本.jp/a', []],
            'japanese after a hyphen in the host' => ['https://my-例え.jp/a', []],
            'japanese after an underscore in the host' => ['https://a_例え.jp', []],
            'japanese top-level domain' => ['https://example.みんな/', []],
            'emoji host label' => ['https://www.☕.jp/', []],
            'two emoji host labels' => ['https://www.☕.☕.jp/', []],
            'a url after a japanese host' => ['https://www.例え.jp/ https://example.com/a', ['https://example.com/a']],
            'dot then a full-width space' => ['https://example.com.　次', ['https://example.com']],
            'dot then a corner bracket' => ['「https://example.com.」', ['https://example.com']],
            'dot then a sign' => ['https://example.com.★', ['https://example.com']],
            'dot then a tag' => ['<https://example.com.>a.b', ['https://example.com']],
            'dots then japanese' => ['https://example.com...続き', ['https://example.com']],
            'dot then japanese in the path' => ['https://example.com/a.例え', ['https://example.com/a']],
            'hyphen then japanese in the query' => ['https://example.com?a-例え', ['https://example.com?a-']],
            'a mail address later in the sentence' => ['https://example.comの窓口はinfo@example.jp', ['https://example.com']],
            'dot after a port' => ['http://localhost:8080.次に', ['http://localhost:8080']],
            'dot, a sign and dots' => ['https://example.com.★...', ['https://example.com']],
            'japanese host after a numeric password' => ['https://user:80@日本.jp', []],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('urlCutCases')]
    public function test_a_url_is_cut_at_the_first_non_url_character(string $text, array $expected): void
    {
        $this->assertSame($expected, BodyText::urls($text));
        preg_match_all('/<a href="([^"]*)"/', (string) BodyText::render($text), $hrefs);
        $this->assertSame(array_map(e(...), $expected), $hrefs[1]); // the link drawn is what a card is fetched for
    }

    public function test_linkify_ts_runs_the_same_pattern(): void
    {
        $pattern = (new ReflectionClassConstant(BodyText::class, 'URL'))->getValue();

        $this->assertStringContainsString(
            'const URL = /'.substr($pattern, 1, -1).'/g;',
            (string) file_get_contents(base_path('resources/js/lib/linkify.ts')),
        );
    }

    #[DataProvider('hostPatterns')]
    public function test_the_modern_client_reads_a_host_with_the_same_patterns(string $name): void
    {
        $pattern = (new ReflectionClassConstant(BodyText::class, $name))->getValue();

        $this->assertStringContainsString(
            "const {$name} = /".substr($pattern, 1, strrpos($pattern, '%') - 1).'/'.substr($pattern, strrpos($pattern, '%') + 1).';',
            (string) file_get_contents(base_path('resources/js/lib/linkify.ts')),
        );
    }

    /** @return list<array{string}> */
    public static function hostPatterns(): array
    {
        return [['OPEN_AUTHORITY'], ['HOST_GOES_ON']];
    }

    public function test_a_body_that_is_not_valid_utf8_still_renders(): void
    {
        $this->assertStringContainsString('href="https://example.com/a"', (string) BodyText::render("https://example.com/a \xE4 https://b.example.\xE4"));
    }

    public function test_a_body_at_the_column_cap_matches_without_a_pcre_error(): void
    {
        $bodies = ['https://'.str_repeat('a.', 32000), str_repeat('http://日', 7000), 'https://a'.str_repeat('.', 64000), 'https://'.str_repeat('a日', 20000), str_repeat('https://ab.日', 4500)];

        foreach ($bodies as $body) {
            BodyText::render($body);
            $this->assertSame(PREG_NO_ERROR, preg_last_error(), preg_last_error_msg());
        }
    }

    public function test_an_apostrophe_or_tag_character_cannot_leave_the_href(): void
    {
        $html = (string) BodyText::render("https://example.com/it's<b>x</b>");

        $this->assertStringContainsString('href="https://example.com/it&#039;s"', $html);
        $this->assertStringContainsString('>https://example.com/it&#039;s<span', $html);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function test_excerpt_collapses_newlines_to_spaces(): void
    {
        $this->assertSame('a b c', BodyText::excerpt("a\nb\r\nc"));
    }

    public function test_excerpt_truncates_to_display_width_108_without_an_ellipsis(): void
    {
        $this->assertSame(str_repeat('a', 108), BodyText::excerpt(str_repeat('a', 200)));
    }

    public function test_excerpt_counts_full_width_characters_as_two(): void
    {
        // 60 full-width characters span display width 120; the excerpt keeps 54 (width 108).
        $this->assertSame(str_repeat('あ', 54), BodyText::excerpt(str_repeat('あ', 60)));
    }

    public function test_excerpt_of_null_is_empty(): void
    {
        $this->assertSame('', BodyText::excerpt(null));
    }

    public function test_excerpt_strips_decoration_tags(): void
    {
        $this->assertSame('Bold and plain', BodyText::excerpt('<op:b>Bold</op:b> and plain'));
    }

    public function test_excerpt_strips_entity_encoded_decoration_tags(): void
    {
        $this->assertSame('Bold', BodyText::excerpt('&lt;op:b&gt;Bold&lt;/op:b&gt;'));
    }

    public function test_excerpt_strips_decoration_tags_with_attributes(): void
    {
        $this->assertSame('Hi', BodyText::excerpt('<op:color color="red">Hi</op:color>'));
    }

    public function test_excerpt_leaves_non_decoration_tags_for_blade_to_escape(): void
    {
        // Only op:* tags are decoration; a literal <b> is kept and escaped at output time.
        $this->assertSame('<b>keep</b>', BodyText::excerpt('<b>keep</b>'));
    }
}
