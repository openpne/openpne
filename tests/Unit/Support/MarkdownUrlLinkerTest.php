<?php

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use App\Support\MarkdownUrlLinker;
use App\Support\UrlRangeTextParser;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\Autolink\EmailAutolinkParser;
use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\MarkdownConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MarkdownUrlLinkerTest extends TestCase
{
    /**
     * @param  list<string>  $urls
     */
    #[DataProvider('bodies')]
    #[DataProvider('parsedBodies')]
    public function test_links_a_bare_url_in_the_parsed_text(string $body, array $urls, string $text): void
    {
        $html = MarkdownText::render($body)->toHtml();
        preg_match_all('~<a href="([^"]*)"~', $html, $hrefs);

        $this->assertSame($urls, MarkdownText::urls($body));
        $this->assertSame($urls, array_map(fn (string $href) => html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $hrefs[1]));
        $this->assertSame($text, trim(html_entity_decode(strip_tags(preg_replace('~<span class="sr-only"[^>]*></span>~', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * @return array<string, array{string, list<string>, string}>
     */
    public static function bodies(): array
    {
        return [
            'hiragana after the url' => ['https://youtu.be/abcです', ['https://youtu.be/abc'], 'https://youtu.be/abcです'],
            'full-width period' => ['https://example.com/a。次', ['https://example.com/a'], 'https://example.com/a。次'],
            'full-width parentheses' => ['（https://example.com）', ['https://example.com'], '（https://example.com）'],
            'right after japanese' => ['こちらhttps://e.com/a', ['https://e.com/a'], 'こちらhttps://e.com/a'],
            'www joined to a longer host' => ['stg-www.example.jp foo.www.example.com', [], 'stg-www.example.jp foo.www.example.com'],
            'www in a path or a query' => ['example.com/www.foo.com ?u=www.x.com a_www.e.com', [], 'example.com/www.foo.com ?u=www.x.com a_www.e.com'],
            'www after a label colon' => ['HP:www.example.com', ['http://www.example.com'], 'HP:www.example.com'],
            'www right after japanese' => ['こちらwww.e.com/a', ['http://www.e.com/a'], 'こちらwww.e.com/a'],
            'after an ascii letter' => ['ahttps://e.com/a', [], 'ahttps://e.com/a'],
            'after a digit' => ['1https://e.com/a', [], '1https://e.com/a'],
            'after a shown underscore' => ['a_https://e.com/a', [], 'a_https://e.com/a'],
            'after an escaped underscore' => ['\\_https://e.com/a', [], '_https://e.com/a'],
            'after an unclosed underscore' => ['x _https://e.com/a', [], 'x _https://e.com/a'],
            'after an unclosed asterisk' => ['x *https://e.com/a', ['https://e.com/a'], 'x *https://e.com/a'],
            'japanese path' => ['https://ja.wikipedia.org/wiki/日本語', ['https://ja.wikipedia.org/wiki/'], 'https://ja.wikipedia.org/wiki/日本語'],
            'right after the host' => ['https://example.comです', ['https://example.com'], 'https://example.comです'],
            'www host' => ['www.example.comです', ['http://www.example.com'], 'www.example.comです'],
            'dotted text after the host' => ['https://openpne.jpでv4.0を公開', ['https://openpne.jp'], 'https://openpne.jpでv4.0を公開'],
            'mid-label cut' => ['https://example.com東京.jp/', ['https://example.com'], 'https://example.com東京.jp/'],
            'dotless host with a japanese path' => ['http://intranet/資料', ['http://intranet/'], 'http://intranet/資料'],
            'port kept before a japanese path' => ['https://example.com:8080/資料', ['https://example.com:8080/'], 'https://example.com:8080/資料'],
            'trailing rules applied after the cut' => ['https://e.com/a.です', ['https://e.com/a'], 'https://e.com/a.です'],
            'inside parentheses' => ['(https://e.com/aです)', ['https://e.com/a'], '(https://e.com/aです)'],
            'inside emphasis' => ['**https://e.com/aです**', ['https://e.com/a'], 'https://e.com/aです'],
            'url inside the shortened range' => ['https://e.com/aです(https://f.com)', ['https://e.com/a', 'https://f.com'], 'https://e.com/aです(https://f.com)'],
            'url after a cut url and japanese' => ['こちらhttps://a.com/xとhttps://b.com/y', ['https://a.com/x', 'https://b.com/y'], 'こちらhttps://a.com/xとhttps://b.com/y'],
            'url after a query cut and japanese' => ['https://e.com?aとhttps://f.com/x', ['https://e.com?a', 'https://f.com/x'], 'https://e.com?aとhttps://f.com/x'],
            'url after a fragment cut and japanese' => ['https://e.com#aとhttps://f.com/x', ['https://e.com#a', 'https://f.com/x'], 'https://e.com#aとhttps://f.com/x'],
            'url after a host cut and japanese' => ['詳細はhttps://example.comまたはhttps://f.com/x', ['https://example.com', 'https://f.com/x'], '詳細はhttps://example.comまたはhttps://f.com/x'],
            'no url read inside one refused at its host' => ['https://日本.jp/aとhttps://b.com', [], 'https://日本.jp/aとhttps://b.com'],
            'no url read inside one with a bracket in its query' => ['https://e.com/?a[b]です(https://f.com)', ['https://e.com/?a[b]'], 'https://e.com/?a[b]です(https://f.com)'],
            'time after the host' => ['https://example.comで19:00から', ['https://example.com'], 'https://example.comで19:00から'],
            'port with no path after the cut' => ['https://example.comです:8080', ['https://example.com'], 'https://example.comです:8080'],
            'host starts in japanese' => ['https://日本.jp', [], 'https://日本.jp'],
            'www label starts in japanese' => ['https://www.例え.jp/', [], 'https://www.例え.jp/'],
            'trimming carries the cut back to a label end' => ['https://example.org._例え.jp/', [], 'https://example.org._例え.jp/'],
            'trailing question mark after a port is not a query' => ['https://example.orgです:8080?', ['https://example.org'], 'https://example.orgです:8080?'],
            'url on the next line of a shortened paragraph' => ["https://e.com/aです\nhttps://f.com/b", ['https://e.com/a', 'https://f.com/b'], "https://e.com/aです\nhttps://f.com/b"],
            'url in the next paragraph' => ["https://e.com/aです(x\n\nhttps://f.com/b", ['https://e.com/a', 'https://f.com/b'], "https://e.com/aです(x\nhttps://f.com/b"],
            'ip address then japanese' => ['http://192.168.1.1にアクセス', ['http://192.168.1.1'], 'http://192.168.1.1にアクセス'],
            'upper-case host then japanese' => ['https://EXAMPLE.COMです', ['https://EXAMPLE.COM'], 'https://EXAMPLE.COMです'],
            'underscore then period before a japanese label' => ['https://example.org_.例え.jp/', [], 'https://example.org_.例え.jp/'],
            'trimmed underscore before a period then japanese' => ['https://www.example_.日本.jp/', [], 'https://www.example_.日本.jp/'],
            'hyphen before the cut in the host' => ['https://example.com-東京.jp/', [], 'https://example.com-東京.jp/'],
            'trimming carries the cut back to the scheme' => ['https://_日本.jp', [], 'https://_日本.jp'],
            'trimming carries the cut back to the userinfo' => ['https://user@_日本.jp', [], 'https://user@_日本.jp'],
            'ascii period then japanese' => ['https://example.com.です', [], 'https://example.com.です'],
            'non-ascii latin letter in the path' => ['https://de.wikipedia.org/wiki/München', ['https://de.wikipedia.org/wiki/M'], 'https://de.wikipedia.org/wiki/München'],
            'rest after a path cut is read again' => ['https://e.com/aです*x*', ['https://e.com/a'], 'https://e.com/aですx'],
            'third label starts in japanese' => ['https://a.b.例え.jp/', [], 'https://a.b.例え.jp/'],
            'japanese host after userinfo' => ['https://user@日本.jp', [], 'https://user@日本.jp'],
            'japanese in the user name' => ['https://team.exampleあ@example.org/path', [], 'https://team.exampleあ@example.org/path'],
            'japanese in the password' => ['https://user:pässword@example.org/', [], 'https://user:pässword@example.org/'],
            'katakana user name' => ['https://ユーザー@example.org/', [], 'https://ユーザー@example.org/'],
            'user name made of the text before a mail address' => ['https://e.comですuser@example.com', [], 'https://e.comですuser@example.com'],
            'port then path' => ['https://example.comです:8080/x', [], 'https://example.comです:8080/x'],
            'port then query' => ['https://example.comです:8080?q=1', [], 'https://example.comです:8080?q=1'],
            'port then fragment' => ['https://example.comです:8080#f', [], 'https://example.comです:8080#f'],
            'refused authority leaves the rest to be read' => ['https://日本.jp/*x*', [], 'https://日本.jp/x'],
            'japanese after a port' => ['https://example.com:8080です', ['https://example.com:8080'], 'https://example.com:8080です'],
            'japanese after an ipv6 host' => ['https://[::1]あ', ['https://[::1]'], 'https://[::1]あ'],
            'ascii url unchanged' => ['https://e.com/a_b_c', ['https://e.com/a_b_c'], 'https://e.com/a_b_c'],
            'emphasis splitting an ascii url' => ['**https://e.com**/a', [], 'https://e.com/a'],
            'brackets in a query' => ['https://e.com/?a[]=1', ['https://e.com/?a[]=1'], 'https://e.com/?a[]=1'],
            'escaped underscore' => ['https://e.com/a\_b', ['https://e.com/a_b'], 'https://e.com/a_b'],
            'entity right before the scheme' => ['&#97;https://e.com/a', [], 'ahttps://e.com/a'],
            'entity in the query' => ['https://e.com/?a=1&amp;b=2', ['https://e.com/?a=1&b=2'], 'https://e.com/?a=1&b=2'],
            'entity at the end' => ['https://e.com/a&amp;', ['https://e.com/a&'], 'https://e.com/a&'],
            'entity in the authority' => ['https://example.com&#58;8080/a', ['https://example.com:8080/a'], 'https://example.com:8080/a'],
            'entity in the scheme' => ['https&#x3A;//e.com/a', ['https://e.com/a'], 'https://e.com/a'],
            'escaped colon in the scheme' => ['https\\://e.com/a', ['https://e.com/a'], 'https://e.com/a'],
        ];
    }

    /**
     * @return array<string, array{string, list<string>, string}>
     */
    public static function parsedBodies(): array
    {
        return [
            'underscore pair in a path is text' => ['https://e.com/__init__.py', ['https://e.com/__init__.py'], 'https://e.com/__init__.py'],
            'emphasis pair in a path' => ['https://e.com/*x*', [], 'https://e.com/x'],
            'emphasis pair inside a word' => ['https://e.com/a*b*c', [], 'https://e.com/abc'],
            'trailing underscores leave a fragment' => ['https://docs.python.org/3/reference/datamodel.html#object.__init__', ['https://docs.python.org/3/reference/datamodel.html#object.__init'], 'https://docs.python.org/3/reference/datamodel.html#object.__init__'],
            'emphasis pair after underscores' => ['https://e.com/path_with_*star*', [], 'https://e.com/path_with_star'],
            'code ends a host' => ['https://e.com`x`.jp/', ['https://e.com'], 'https://e.comx.jp/'],
            'underscored name in a path' => ['https://x.com/_name_/status/1', ['https://x.com/_name_/status/1'], 'https://x.com/_name_/status/1'],
            'tildes in a path are text' => ['https://e.com/~a~b', ['https://e.com/~a~b'], 'https://e.com/~a~b'],
            'unpaired underscores' => ['https://e.com/_next/static/a_b.js', ['https://e.com/_next/static/a_b.js'], 'https://e.com/_next/static/a_b.js'],
            'parenthesis after an underscore' => ['https://ja.wikipedia.org/wiki/Foo_(bar)', ['https://ja.wikipedia.org/wiki/Foo_(bar)'], 'https://ja.wikipedia.org/wiki/Foo_(bar)'],
            'angle brackets keep a pair' => ['<https://e.com/__init__.py>', ['https://e.com/__init__.py'], 'https://e.com/__init__.py'],
            'escaped pair' => ['https://e.com/\_\_init\_\_.py', ['https://e.com/__init__.py'], 'https://e.com/__init__.py'],
            'underscores around a japanese label' => ['https://example.org._日本_.jp/', [], 'https://example.org._日本_.jp/'],
            'underscores around a japanese user name' => ['https://user._名前_@example.org/path', [], 'https://user._名前_@example.org/path'],
            'underscores inside the host' => ['https://foo._bar_.example.org/', ['https://foo._bar_.example.org/'], 'https://foo._bar_.example.org/'],
            'star emphasis inside the host' => ['https://foo.*bar*.example.org/', [], 'https://foo.bar.example.org/'],
            'www after emphasis in a path' => ['https://good.com/*a*www.evil.com', [], 'https://good.com/awww.evil.com'],
            'strong before underscores in the host' => ['**注意**https://foo._bar_.example.org/', ['https://foo._bar_.example.org/'], '注意https://foo._bar_.example.org/'],
            'emphasis before a japanese label' => ['*a*https://example.org._日本_.jp/', [], 'ahttps://example.org._日本_.jp/'],
            'strong before and after' => ['**注意**https://e.com/a**b**', [], '注意https://e.com/ab'],
            'strong around an ascii url' => ['**https://e.com/a**', ['https://e.com/a'], 'https://e.com/a'],
            'strong after an ascii url' => ['**a**https://e.com/b', ['https://e.com/b'], 'ahttps://e.com/b'],
            'code after the url' => ['https://e.com/a`x`', ['https://e.com/a'], 'https://e.com/ax'],
            'japanese emphasis after the url' => ['https://e.com/a*注意*', ['https://e.com/a'], 'https://e.com/a注意'],
            'japanese strong after the url' => ['https://e.com/a**です**', ['https://e.com/a'], 'https://e.com/aです'],
            'strong japanese label after the host' => ['https://example.com**東京**.jp/', ['https://example.com'], 'https://example.com東京.jp/'],
            'ascii strong after the url' => ['https://e.com/a_b**c**', [], 'https://e.com/a_bc'],
            'code before the url' => ['`x`https://e.com/a', ['https://e.com/a'], 'xhttps://e.com/a'],
            'link before the url' => ['[a](https://a.org)https://e.com/a', ['https://a.org', 'https://e.com/a'], 'ahttps://e.com/a'],
            'image before the url' => ['![i](https://i.org/a.png)https://e.com/a', ['https://e.com/a'], 'ihttps://e.com/a'],
            'emphasis marks around the url' => ['_https://e.com/a_', ['https://e.com/a'], 'https://e.com/a'],
            'strong marks around the url' => ['__https://e.com/a__', ['https://e.com/a'], 'https://e.com/a'],
            'strong text before the url' => ['**a**https://e.com/a', ['https://e.com/a'], 'ahttps://e.com/a'],
            'url as a link label' => ['[https://e.com](https://f.com)', ['https://f.com'], 'https://e.com'],
            'url in a code span' => ['`https://e.com/a`', [], 'https://e.com/a'],
            'url in an image' => ['![https://e.com/a](https://f.com/i.png)', [], 'https://e.com/a'],
            'url after a line break' => ["x\nhttps://e.com/a", ['https://e.com/a'], "x\nhttps://e.com/a"],
            'no mail inside a url' => ['https://u:p@e.com/a', ['https://u:p@e.com/a'], 'https://u:p@e.com/a'],
            'no mail inside a split url' => ['https://e.com/*a*?to=x@e.com', [], 'https://e.com/a?to=x@e.com'],
            'tilde in a url and a later tilde' => ['研究室 https://www.example.ac.jp/~tanaka/ です。受付は10~12時。', ['https://www.example.ac.jp/~tanaka/'], '研究室 https://www.example.ac.jp/~tanaka/ です。受付は10~12時。'],
            'underscore in a url and a later underscore' => ["https://x.com/_tanaka のポスト\n(^_^)", ['https://x.com/_tanaka'], "https://x.com/_tanaka のポスト\n(^_^)"],
            'emphasis around a url' => ['_https://e.com/a_', ['https://e.com/a'], 'https://e.com/a'],
            'strikethrough after a url' => ['https://e.com/a~~b~~', [], 'https://e.com/ab'],
            'a bracket ends the range' => ['https://e.com/?q=[_x_](https://y.org)', ['https://y.org'], 'https://e.com/?q=x'],
            'no range after a letter' => ['ahttps://e.com/_x_', [], 'ahttps://e.com/x'],
            'no www range after a period' => ['x.www.e.com/_x_', [], 'x.www.e.com/x'],
            'www range after a space' => ['see www.e.com/_x_', ['http://www.e.com/_x'], 'see www.e.com/_x_'],
            'range in a link label' => ['[https://e.com/_a_](https://f.com)', ['https://f.com'], 'https://e.com/_a_'],
            'range in a plain bracket' => ['[see https://example.org/_x_]', ['https://example.org/_x'], '[see https://example.org/_x_]'],
            'range after japanese' => ['こちらhttps://e.com/_x_ です', ['https://e.com/_x'], 'こちらhttps://e.com/_x_ です'],
            'html before the url' => ['<b>https://e.com/a', ['https://e.com/a'], '<b>https://e.com/a'],
            'unfinished www before a url' => ['see www. and https://e.com/a', ['https://e.com/a'], 'see www. and https://e.com/a'],
        ];
    }

    public function test_links_only_the_url_after_a_prefix_that_matched_nothing(): void
    {
        $this->assertMatchesRegularExpression('~^<p>see www\. and <a [^>]*>https://e\.com/a<~', MarkdownText::render('see www. and https://e.com/a')->toHtml());
    }

    public function test_reads_a_range_from_a_prefix_in_any_case(): void
    {
        $body = 'see Www.e.com/_x_ and HTTPS://e.com/_y_ _z_';

        $this->assertSame(['Www.e.com/_x', 'HTTPS://e.com/_y'], MarkdownText::urls($body));
        $this->assertSame('see Www.e.com/_x_ and HTTPS://e.com/_y_ z', trim(strip_tags(preg_replace('~<span class="sr-only"[^>]*></span>~', '', MarkdownText::render($body)->toHtml()))));
    }

    /** The linker reads these private constants of league's final classes by reflection. */
    public function test_reads_the_rules_league_keeps_private(): void
    {
        $this->assertStringContainsString('(?:%s)://', (string) (new \ReflectionClassConstant(UrlAutolinkParser::class, 'REGEX'))->getValue());
        $this->assertStringStartsWith('(?:\G|(?<!', (string) (new \ReflectionClassConstant(EmailAutolinkParser::class, 'REGEX'))->getValue());
    }

    public function test_a_range_reads_a_url_only_up_to_where_the_range_ends(): void
    {
        $regex = (new \ReflectionMethod(UrlRangeTextParser::class, 'regex'))->invoke(null);
        $read = fn (string $text): string => preg_match($regex, $text, $match) === 1 ? $match[0] : '';

        $this->assertSame(3, substr_count($regex, '|\~(?!\~)|'));
        $this->assertSame('http://a.com/b', $read('http://a.com/b*c'));
        $this->assertSame('http://a.com/b?c', $read('http://a.com/b?c[d]e'));
        $this->assertSame('http://a.com/b?c', $read('http://a.com/b?c]d'));
        $this->assertSame('www.a.com/~b?c~d#e', $read('www.a.com/~b?c~d#e~~f'));
    }

    public function test_reads_an_ascii_run_without_checking_its_utf8_at_each_offset(): void
    {
        $ascii = (new \ReflectionMethod(MarkdownUrlLinker::class, 'asciiUrlRegex'))->invoke(null);

        $this->assertSame(preg_replace('/~ixuA$/', '~ixA', MarkdownUrlLinker::urlRegex()), $ascii);
    }

    public function test_reads_again_after_the_ascii_characters_league_takes_into_a_path_query_or_fragment(): void
    {
        $set = (string) (new \ReflectionClassConstant(MarkdownUrlLinker::class, 'URL_ASCII'))->getValue();
        foreach (range(0x21, 0x7E) as $code) {
            $c = chr($code);
            $read = false;
            foreach (['https://e.com/a', 'https://e.com/?a', 'https://e.com/#a'] as $head) {
                $read = $read || (preg_match(MarkdownUrlLinker::urlRegex(), $head.($c === '%' ? '%41' : $c).'b', $m) === 1 && str_ends_with($m[0], 'b'));
            }
            $this->assertSame($read && ! in_array($c, ['[', ']'], true), str_contains($set, $c), $c);
        }
    }

    public function test_cuts_the_same_in_operator_text_a_table_and_a_heading(): void
    {
        $this->assertStringContainsString('<a href="https://youtu.be/abc"', MarkdownText::renderOperator('https://youtu.be/abcです')->toHtml());
        $this->assertStringContainsString('<a href="https://e.com/a"', MarkdownText::render("| a |\n|---|\n| https://e.com/aです |")->toHtml());
        $this->assertSame(['https://e.com/a'], MarkdownText::urls('# https://e.com/aです'));
        $this->assertSame(['https://example.com/', 'mailto:info@example.com'], MarkdownText::urls('https://example.com/資料?to=info@example.com'));
        $this->assertSame(['mailto:x@example.com'], MarkdownText::urls('https://ユーザー@example.org/x@example.com'));
        $this->assertSame(['https://e.com/a', 'mailto:b@e.com', 'https://f.com/b'], MarkdownText::urls("| https://e.com/a | b@e.com |\n|---|---|\n| https://f.com/b | x |"));
        $this->assertSame(['https://e.com/a'], MarkdownText::urls("|https://e.com/a|b|\n|---|---|\n|x|"));
        $this->assertSame(['mailto:a_b@e.com'], MarkdownText::urls('a\_b@e.com'));
        $this->assertSame(['mailto:info@www.example.co.jp'], MarkdownText::urls('info@www.example.co.jp'), 'www inside a mail address');
        $this->assertSame(['mailto:www.info@example.co.jp', 'mailto:www.a.b@e.com', 'mailto:www.notes+tag@example.org'], MarkdownText::urls('連絡先www.info@example.co.jp www.a.b@e.com 連絡先:www.notes+tag@example.org'), 'a mail address starting with www');
        $this->assertSame(['https://user:pw@e.com/x'], MarkdownText::urls('https://user:pw@e.com/x'), 'a mail address inside a URL that starts first');
        $this->assertSame([], MarkdownText::urls("portal。www.example.org/guide\n\nportal．www.example.org/guide\n\nportal｡www.example.org/guide"), 'what a host name reads as a full stop');
        $this->assertSame(['http://www.example.org/guide', 'http://www.example.org/guide'], MarkdownText::urls("portal、www.example.org/guide\n\n連絡先：www.example.org/guide"), 'other full-width punctuation');
        $this->assertSame(['mailto:www._notes_+tag@example.org'], MarkdownText::urls('mail www._notes_+tag@example.org'), 'a mail address whose underscores could pair');
        $this->assertSame(['y'], MarkdownText::urls('https://e.com/?q=[x](y)'), 'a link in a query is read as a link');
        $this->assertSame(['https://z.org'], MarkdownText::urls("https://e.com/?a[0]=1\n\n[0]: https://z.org"), 'a reference in a query is read as a reference');
        $this->assertSame(['https://e.com/?a[0]=1'], MarkdownText::urls('https://e.com/?a[0]=1'));
        $this->assertSame(['https://f.com'], MarkdownText::urls('`x@e.com` [y@e.com](https://f.com)'.PHP_EOL.PHP_EOL.'z@e.com-'), 'no mail in code, in a link label, or ending in a hyphen');
    }

    /**
     * The copied trailing rules and the Link shape the wrapper reads: league's own result for an ASCII
     * URL before a space must equal the wrapper's for the same URL before Japanese.
     */
    #[DataProvider('asciiUrls')]
    public function test_ends_a_cut_url_as_league_ends_one_before_a_space(string $url): void
    {
        $league = new Environment([]);
        $league->addExtension(new CommonMarkCoreExtension);
        $league->addExtension(new StrikethroughExtension);
        $league->addExtension(new AutolinkExtension);

        $wrapped = new Environment([]);
        $wrapped->addExtension(new CommonMarkCoreExtension);
        $wrapped->addExtension(new StrikethroughExtension);
        $wrapped->addEventListener(DocumentParsedEvent::class, new MarkdownUrlLinker);

        $expected = trim((new MarkdownConverter($league))->convert($url.' ')->getContent());
        $actual = trim((new MarkdownConverter($wrapped))->convert($url.'です')->getContent());

        $this->assertStringContainsString('<a ', $expected);
        $this->assertSame($expected, str_replace('です', '', $actual));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function asciiUrls(): array
    {
        $urls = ['https://e.com/a', 'www.e.com/a', 'https://e.com', 'https://e.com/a.', 'https://e.com/a?!.,:*_~', 'https://e.com/a)',
            'https://e.com/(a)', 'https://e.com/a))', 'https://e.com/(a))',
            'https://e.com/a);', 'https://e.com/a&b;)', 'https://e.com/a*', 'https://e.com/a_', 'https://e.com/a~',
            'https://e.com/?q=1', 'https://e.com/#f', 'https://u:p@e.com/a', 'https://e.com:8080/a.'];

        return array_combine($urls, array_map(fn (string $url) => [$url], $urls));
    }
}
