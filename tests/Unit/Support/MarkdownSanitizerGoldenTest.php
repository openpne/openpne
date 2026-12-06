<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Tests\TestCase;

/**
 * Byte-exact output of the Markdown pipeline, so an upgrade of symfony/html-sanitizer or
 * league/commonmark that changes what a stored body renders as fails here rather than on a page.
 */
class MarkdownSanitizerGoldenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://sns.example']);
    }

    #[DataProvider('memberBodies')]
    public function test_a_member_body_renders_exactly(string $markdown, string $html): void
    {
        $this->assertSame($html, MarkdownText::render($markdown)->toHtml());
    }

    #[DataProvider('operatorBodies')]
    public function test_operator_text_renders_exactly(string $markdown, string $html): void
    {
        $this->assertSame($html, MarkdownText::renderOperator($markdown)->toHtml());
    }

    /** Raw markup straight into the allowlist, the belt that holds if CommonMark stops escaping HTML. */
    #[DataProvider('rawHtml')]
    public function test_the_sanitizer_alone_reduces_raw_markup_exactly(bool $operator, string $raw, string $html): void
    {
        $sanitizer = (new ReflectionMethod(MarkdownText::class, 'sanitizer'))->invoke(null, $operator);
        $this->assertInstanceOf(HtmlSanitizer::class, $sanitizer);

        $this->assertSame($html, $sanitizer->sanitize($raw));
    }

    #[DataProvider('memberTexts')]
    public function test_the_excerpt_and_plain_text_are_unchanged(string $markdown, string $excerpt, string $plain): void
    {
        $this->assertSame($excerpt, MarkdownText::excerpt($markdown));
        $this->assertSame($plain, MarkdownText::plainText($markdown));
    }

    /** @return array<string, array{string, string}> */
    public static function memberBodies(): array
    {
        return self::MEMBER;
    }

    /** @return array<string, array{string, string, string}> */
    public static function memberTexts(): array
    {
        return array_map(fn (array $case): array => [$case[0], ...self::TEXT[$case[0]]], self::MEMBER);
    }

    /** @return array<string, array{string, string}> */
    public static function operatorBodies(): array
    {
        return self::OPERATOR;
    }

    /** @return array<string, array{bool, string, string}> */
    public static function rawHtml(): array
    {
        return self::RAW;
    }

    private const MEMBER = [
        'headings' => ["# h1\n## h2\n### h3\n#### h4\n##### h5\n###### h6\nSetext\n===", "<h1>h1</h1>\n<h2>h2</h2>\n<h3>h3</h3>\n<h4>h4</h4>\n<h5>h5</h5>\n<h6>h6</h6>\n<h1>Setext</h1>\n"],
        'inline marks' => ['**strong** *em* ~~del~~ `code <&>"\' = + @` ***both***', "<p><strong>strong</strong> <em>em</em> <del>del</del> <code>code &lt;&amp;&gt;&#34;&#039; &#61; &#43; &#64;</code> <em><strong>both</strong></em></p>\n"],
        'fenced code with an info string' => ["```php\n<?php echo \"<b>&amp;</b>\"; // 'q' = `t`\n```", "<pre><code>&lt;?php echo &#34;&lt;b&gt;&amp;amp;&lt;/b&gt;&#34;; // &#039;q&#039; &#61; &#96;t&#96;\n</code></pre>\n"],
        'indented code' => ["    <div class=\"x\">\n      tab\there\n    </div>", "<pre><code>&lt;div class&#61;&#34;x&#34;&gt;\n  tab\there\n&lt;/div&gt;\n</code></pre>\n"],
        'nested and ordered lists' => ["3. three\n4. four\n   - a\n   - b\n     1. deep\n\n- [ ] task\n- [x] done", "<ol>\n<li>three</li>\n<li>four\n<ul>\n<li>a</li>\n<li>b\n<ol>\n<li>deep</li>\n</ol>\n</li>\n</ul>\n</li>\n</ol>\n<ul>\n<li>[ ] task</li>\n<li>[x] done</li>\n</ul>\n"],
        'table with alignment' => ["| left | centre | right |\n|:-----|:------:|------:|\n| a | **b** | `c` |\n| 1 | 2 |", "<table>\n<thead>\n<tr>\n<th>left</th>\n<th>centre</th>\n<th>right</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td>a</td>\n<td><strong>b</strong></td>\n<td><code>c</code></td>\n</tr>\n<tr>\n<td>1</td>\n<td>2</td>\n<td></td>\n</tr>\n</tbody>\n</table>\n"],
        'blockquote and rule' => ["> quoted\n> > nested\n\n---\n\n***", "<blockquote>\n<p>quoted</p>\n<blockquote>\n<p>nested</p>\n</blockquote>\n</blockquote>\n<hr />\n<hr />\n"],
        'hard breaks' => ["two spaces  \nbackslash\\\nsoft\nbreak", "<p>two spaces<br />\nbackslash<br />\nsoft<br />\nbreak</p>\n"],
        'links of every kind' => ['[abs](https://example.org/p?a=1&b="2"#f) <https://example.org/x_(y)> https://例え.jp/パス?q=日本 www.example.net/w mail@example.com [rel](/diary/1) [frag](#top) [mailto](mailto:a@b.c) [js](javascript:alert(1)) [vb](VBScript:x) [data](data:text/html;base64,PHNjcmlwdD4=) [sp]( https://example.org/space ) [title](https://example.org "t\'q")', "<p><a href=\"https://example.org/p?a&#61;1&amp;b&#61;%222%22#f\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">abs<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a> <a href=\"https://example.org/x_(y)\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">https://example.org/x_(y)<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a> <a href=\"https://例え.jp/パス?q&#61;日本\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">https://例え.jp/パス?q&#61;日本<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a> <a href=\"http://www.example.net/w\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">www.example.net/w<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">mail&#64;example.com</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">rel</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">frag</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">mailto</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">js</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">vb</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">data</a> <a href=\"https://example.org/space\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">sp<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a> <a href=\"https://example.org\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">title<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a></p>\n"],
        'a link to this site' => ['[me](https://sns.example/diary/1) https://sns.example:443/x https://sns.example:8443/y', "<p><a href=\"https://sns.example/diary/1\">me</a> <a href=\"https://sns.example:443/x\">https://sns.example:443/x</a> <a href=\"https://sns.example:8443/y\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">https://sns.example:8443/y<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a></p>\n"],
        'reference links' => ["[ref][1] and [ref2]\n\n[1]: https://example.org/r \"title\"\n[ref2]: <https://example.org/r 2>", "<p><a href=\"https://example.org/r\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">ref<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a> and <a href=\"https://example.org/r%202\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">ref2<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a></p>\n"],
        'entities and characters' => ["&amp; &copy; &#x1F600; &#0; &nbsp;x &bogus; < > \" ' ` = 日本語 👨‍👩‍👧 é e\u{0301} \u{200B}zw \u{FEFF}bom", "<p>&amp; © 😀 � \u{00A0}x &amp;bogus; &lt; &gt; &#34; &#039; &#96; &#61; 日本語 👨‍👩‍👧 é e\u{0301} \u{200B}zw \u{FEFF}bom</p>\n"],
        'a NUL and control characters' => ["a\x00b\x01c\x7Fd\u{0085}e\u{2028}f", "<p>a�b\x01c\x7Fd\u{0085}e\u{2028}f</p>\n"],
        'raw html is text' => ["<script>alert(1)</script>\n<img src=x onerror=alert(1)>\n<a href=\"javascript:x\">a</a>\n<!-- c -->\n<div>\n\n*md*\n\n</div>", "&lt;script&gt;alert(1)&lt;/script&gt;\n&lt;img src&#61;x onerror&#61;alert(1)&gt;\n&lt;a href&#61;&#34;javascript:x&#34;&gt;a&lt;/a&gt;\n&lt;!-- c --&gt;\n&lt;div&gt;\n<p><em>md</em></p>\n&lt;/div&gt;\n"],
        'images as alt text' => ['![alt **b** `c`](https://example.org/a.png "t") ![](https://example.org/empty.png) ![a<b>"q"](javascript:x)', "<p>alt b c  a&lt;b&gt;&#34;q&#34;</p>\n"],
        'emphasis edge cases' => ['__a__b_c_ *a **b** c* snake_case_word 2*3*4 **unclosed', "<p>_<em>a__b_c</em> <em>a <strong>b</strong> c</em> snake_case_word 2<em>3</em>4 **unclosed</p>\n"],
        'html-looking autolink' => ['<https://example.org/<script>> <javascript:alert(1)> <mailto:a@b.c>', "<p>&lt;https://example.org/&lt;script&gt;&gt; <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">javascript:alert(1)</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">mailto:a&#64;b.c</a></p>\n"],
        'empty' => ['', ''],
        'whitespace only' => [" \n\t\n ", ''],
    ];

    private const TEXT = [
        "# h1\n## h2\n### h3\n#### h4\n##### h5\n###### h6\nSetext\n===" => ['h1 h2 h3 h4 h5 h6 Setext', "h1\nh2\nh3\nh4\nh5\nh6\nSetext"],
        '**strong** *em* ~~del~~ `code <&>"\' = + @` ***both***' => ['strong em del code <&>"\' = + @ both', 'strong em del code <&>"\' = + @ both'],
        "```php\n<?php echo \"<b>&amp;</b>\"; // 'q' = `t`\n```" => ['<?php echo "<b>&amp;</b>"; // \'q\' = `t`', '<?php echo "<b>&amp;</b>"; // \'q\' = `t`'],
        "    <div class=\"x\">\n      tab\there\n    </div>" => ['<div class="x"> tab here </div>', "<div class=\"x\">\n  tab\there\n</div>"],
        "3. three\n4. four\n   - a\n   - b\n     1. deep\n\n- [ ] task\n- [x] done" => ['three four a b deep [ ] task [x] done', "three\nfour\n\na\nb\n\ndeep\n\n[ ] task\n[x] done"],
        "| left | centre | right |\n|:-----|:------:|------:|\n| a | **b** | `c` |\n| 1 | 2 |" => ['left centre right a b c 1 2', "left\ncentre\nright\n\na\nb\nc\n\n1\n2"],
        "> quoted\n> > nested\n\n---\n\n***" => ['quoted nested', "quoted\n\nnested"],
        "two spaces  \nbackslash\\\nsoft\nbreak" => ['two spaces backslash soft break', "two spaces\nbackslash\nsoft\nbreak"],
        '[abs](https://example.org/p?a=1&b="2"#f) <https://example.org/x_(y)> https://例え.jp/パス?q=日本 www.example.net/w mail@example.com [rel](/diary/1) [frag](#top) [mailto](mailto:a@b.c) [js](javascript:alert(1)) [vb](VBScript:x) [data](data:text/html;base64,PHNjcmlwdD4=) [sp]( https://example.org/space ) [title](https://example.org "t\'q")' => ['abs https://example.org/x_(y) https://例え.jp/パス?q=日本 www.example.net/w mail@example.com rel frag mailto', 'abs (https://example.org/p?a=1&b=%222%22#f) https://example.org/x_(y) https://例え.jp/パス?q=日本 www.example.net/w mail@example.com rel frag mailto js vb data sp (https://example.org/space) title (https://example.org)'],
        '[me](https://sns.example/diary/1) https://sns.example:443/x https://sns.example:8443/y' => ['me https://sns.example:443/x https://sns.example:8443/y', 'me (https://sns.example/diary/1) https://sns.example:443/x https://sns.example:8443/y'],
        "[ref][1] and [ref2]\n\n[1]: https://example.org/r \"title\"\n[ref2]: <https://example.org/r 2>" => ['ref and ref2', 'ref (https://example.org/r) and ref2 (https://example.org/r%202)'],
        "&amp; &copy; &#x1F600; &#0; &nbsp;x &bogus; < > \" ' ` = 日本語 👨‍👩‍👧 é e\u{0301} \u{200B}zw \u{FEFF}bom" => ["& © 😀 � x &bogus; < > \" ' ` = 日本語 👨‍👩‍👧 é e\u{0301} \u{200B}zw \u{FEFF}bom", "& © 😀 � \u{00A0}x &bogus; < > \" ' ` = 日本語 👨‍👩‍👧 é e\u{0301} \u{200B}zw \u{FEFF}bom"],
        "a\x00b\x01c\x7Fd\u{0085}e\u{2028}f" => ["a�b\x01c\x7Fd e f", "a�b\x01c\x7Fd\u{0085}e\u{2028}f"],
        "<script>alert(1)</script>\n<img src=x onerror=alert(1)>\n<a href=\"javascript:x\">a</a>\n<!-- c -->\n<div>\n\n*md*\n\n</div>" => ['<script>alert(1)</script> <img src=x onerror=alert(1)> <a href="javascript:x">a</a> <!-- c --> <div> md </di', "<script>alert(1)</script>\n<img src=x onerror=alert(1)>\n<a href=\"javascript:x\">a</a>\n<!-- c -->\n<div>\nmd\n\n</div>"],
        '![alt **b** `c`](https://example.org/a.png "t") ![](https://example.org/empty.png) ![a<b>"q"](javascript:x)' => ['alt b c a<b>"q"', 'alt b c  a<b>"q"'],
        '__a__b_c_ *a **b** c* snake_case_word 2*3*4 **unclosed' => ['_a__b_c a b c snake_case_word 234 **unclosed', '_a__b_c a b c snake_case_word 234 **unclosed'],
        '<https://example.org/<script>> <javascript:alert(1)> <mailto:a@b.c>' => ['<https://example.org/<script>> javascript:alert(1) mailto:a@b.c', '<https://example.org/<script>> javascript:alert(1) mailto:a@b.c'],
        '' => ['', ''],
        " \n\t\n " => ['', ''],
    ];

    private const OPERATOR = [
        'images' => ['![ロゴ](https://cdn.example/logo.png "タイトル") ![b](/banner/image/abc) ![d](data:image/png;base64,iVBORw0KGgo=) ![j](javascript:alert(1)) ![p](//cdn.example/p.png) ![r](img/r.png)', "<p><img src=\"https://cdn.example/logo.png\" alt=\"ロゴ\" title=\"タイトル\" /> <img src=\"/banner/image/abc\" alt=\"b\" /> <img alt=\"d\" /> <img alt=\"j\" /> <img src=\"//cdn.example/p.png\" alt=\"p\" /> <img src=\"img/r.png\" alt=\"r\" /></p>\n"],
        'links' => ['[path](/diary/1) [rel](help.html) [frag](#a) [q](?p=1) [ext](https://example.org) [sr](//example.org/x) [mail](mailto:a@b.c) [tel](tel:123) [js](javascript:x) [self](https://sns.example/a)', "<p><a href=\"/diary/1\">path</a> <a href=\"help.html\">rel</a> <a href=\"#a\">frag</a> <a href=\"?p&#61;1\">q</a> <a href=\"https://example.org\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">ext<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a> <a href=\"//example.org/x\" target=\"_blank\" rel=\"noopener noreferrer nofollow\">sr<span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a> <a href=\"mailto:a&#64;b.c\">mail</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">tel</a> <a rel=\"noopener noreferrer nofollow\" target=\"_blank\">js</a> <a href=\"https://sns.example/a\">self</a></p>\n"],
        'raw html is text' => ['<b>bold</b> <img src="/x.png" onerror="y">', "<p>&lt;b&gt;bold&lt;/b&gt; &lt;img src&#61;&#34;/x.png&#34; onerror&#61;&#34;y&#34;&gt;</p>\n"],
        'a linked image' => ['[![alt](/banner/image/a)](https://example.org/target)', "<p><a href=\"https://example.org/target\" target=\"_blank\" rel=\"noopener noreferrer nofollow\"><img src=\"/banner/image/a\" alt=\"alt\" /><span class=\"sr-only\" data-new-tab-notice=\"新しいタブで開く\"></span></a></p>\n"],
    ];

    private const RAW = [
        'script and handlers' => [false, '<p onclick="x()">a<script>alert(1)</script><img src=x onerror=alert(1)>b</p>', '<p>ab</p>'],
        'elements outside the allowlist go with their text' => [false, '<div><span style="color:red">text</span><font>f</font></div><section><p>in</p></section>', ''],
        'dropped containers lose their content' => [false, '<style>p{}</style><noscript><p>n</p></noscript><template><p>t</p></template><iframe src="https://e.org">i</iframe><object>o</object>', ''],
        'svg and math' => [false, '<svg><a xlink:href="javascript:x"><text>s</text></a></svg><math><mtext><table><mglyph><style><img src=x onerror=alert(1)></style></mglyph></table></mtext></math>', ''],
        'link attributes' => [false, '<a href="https://e.org" title="t" onclick="x" target="_self" rel="opener">a</a><a href="javascript:alert(1)">j</a><a href="/rel">r</a><a href=" https://e.org/sp ">s</a><a href="HTTPS://E.ORG">u</a><a href="//e.org/sr">sr</a>', '<a href="https://e.org" rel="noopener noreferrer nofollow" target="_blank">a</a><a rel="noopener noreferrer nofollow" target="_blank">j</a><a rel="noopener noreferrer nofollow" target="_blank">r</a><a rel="noopener noreferrer nofollow" target="_blank">s</a><a href="https://E.ORG" rel="noopener noreferrer nofollow" target="_blank">u</a><a rel="noopener noreferrer nofollow" target="_blank">sr</a>'],
        'malformed markup' => [false, '<p>unclosed <strong>bold <em>both</p><a href=x" onclick=y>q</a><li>orphan</li></td><table><tr><td>c</table>', '<p>unclosed <strong>bold <em>both</em></strong></p><strong><em><a rel="noopener noreferrer nofollow" target="_blank">q</a><li>orphan</li><table><tbody><tr><td>c</td></tr></tbody></table></em></strong>'],
        'comments and cdata' => [false, '<!-- c --><p>a<!-- <script> --></p><![CDATA[<script>]]><?php x ?>', '<p>a</p>]]&gt;'],
        'entities in attributes and text' => [false, '<a href="https://e.org/?a=1&amp;b=2&c=&quot;3&quot;">&lt;t&gt; &amp; &nbsp; &#x27; =+`@</a>', "<a href=\"https://e.org/?a&#61;1&amp;b&#61;2&amp;c&#61;&#34;3&#34;\" rel=\"noopener noreferrer nofollow\" target=\"_blank\">&lt;t&gt; &amp; \u{00A0} &#039; &#61;&#43;&#96;&#64;</a>"],
        'a body and head' => [false, '<html><head><title>t</title><meta http-equiv="refresh" content="0;url=https://e.org"></head><body><p>b</p></body></html>', '<p>b</p>'],
        'images for operator text' => [true, '<img src="/a.png" alt="a" title="t" onerror="x" width="1"><img src="data:image/png;base64,AA=="><img src="javascript:x"><img src="https://e.org/i.png"><img src="//e.org/sr.png"><a href="mailto:a@b.c">m</a><a href="tel:1">t</a>', '<img src="/a.png" alt="a" title="t" /><img /><img /><img src="https://e.org/i.png" /><img src="//e.org/sr.png" /><a href="mailto:a&#64;b.c" rel="noopener noreferrer nofollow" target="_blank">m</a><a rel="noopener noreferrer nofollow" target="_blank">t</a>'],
        'images for a member' => [false, '<img src="https://e.org/i.png" alt="a"><a href="mailto:a@b.c">m</a>', '<a rel="noopener noreferrer nofollow" target="_blank">m</a>'],
    ];
}
