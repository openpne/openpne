<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\OperatorCss;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OperatorCssTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://sns.example.test/base']);
    }

    /** @return array<string, array{string}> */
    public static function kept(): array
    {
        return [
            'relative' => ['@charset "UTF-8"; @import "a.css"; a{background:url(../img/a.png) no-repeat}'],
            'site path' => ['a{background:url("/files/a.png"),url( /b.png )}'],
            'own host' => ['a{background:url(https://sns.example.test:8443/a.png)} b{background:url(//SNS.example.test/a.png)}'],
            'data image' => ['a{background:url(data:image/svg+xml;base64,AAAA)}'],
            'text' => ['a::after{content:"注: ※ © “see” //";quotes:"\\201C" "\\201D"} /* https://other.example */ .日本語{color:red}'],
            'old hacks' => ["a{*zoom:1;_height:1px;filter:progid:DXImageTransform.Microsoft.gradient(startColorstr='#80000000',endColorstr='#80000000');width:expression(1)}"],
            'unterminated' => ['a{background:url(a.png'],
            'text that begins as a url does' => ['a::after{content:"//"} b::after{content:"https://"} i::after{content:"Data: "}'],
            'attribute selector' => ['a[href^="https://"],a[href*= /**/ "//other.example/"]{color:red}'],
            'namespace' => ['@namespace svg url(http://www.w3.org/2000/svg); @namespace "http://www.w3.org/1999/xhtml"; a{b:c}'],
            'full-width names' => ['body　a,.★,.×{font-family:ＭＳ　Ｐゴシック,serif}'],
            'inline image' => ['a{background:url("data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 fill=%27%23fff%27/%3E")}'],
            'full-width name before a parenthesis' => ["a{b:x\u{3000}foo(1) あurl(1)} #\u{3000}url{b:c}"],
            'inline filter' => ['a{filter:url("data:image/svg+xml;utf8,<svg xmlns=\'http://www.w3.org/2000/svg\'><filter id=\'g\'><feColorMatrix type=\'saturate\' values=\'0\'/></filter></svg>#g")}'],
            'inline filter in base64' => ['a{filter:url(data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><filter id="g"/></svg>').'#g)}'],
            'exported inline filter' => ['a{filter:url(DATA:image/svg+xml;charset=utf-8; BASE64,'.base64_encode("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- http://editor.example -->\n<svg version=\"1.1\" xmlns=\"http://www.w3.org/2000/svg\" xmlns:xlink=\"http://www.w3.org/1999/xlink\">\n\t<filter id=\"g\"><feGaussianBlur in=\"SourceGraphic\" stdDeviation=\"5\" /></filter>\n</svg>").'#g)}'],
            'encoded inline filter' => ['a{filter:url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22%3E%3Cfilter%20id=%22g%22/%3E%3C/svg%3E#g")}'],
            'titled inline filter with a style' => ['a{filter:url("data:image/svg+xml,<svg xmlns=\'http://www.w3.org/2000/svg\'><title>Blur: 5/2</title><filter id=\'g\' style=\'color-interpolation-filters:sRGB;x:1\'><desc>soft</desc><feFlood/></filter></svg>#g")}'],
            'inline bitmap with a fragment' => ['a{background:url(data:image/bmp;base64,Qk0=#a)}'],
            'inline font with a fragment' => ['@font-face{src:url(data:font/woff;base64,AAAA#iefix),url(data:application/x-font-woff;base64,AAAA#x),url(data:application/font-woff;base64,AAAA#x)}'],
            'inline font of an application type' => ['@font-face{src:url(data:application/vnd.ms-fontobject;base64,AAAA)}'],
            'inline picture with a fragment' => ['a{background:url(data:image/png;base64,iVBORw0KGgo=#a)}'],
            'line continuation' => ["a{content:\"a\\\nb\"}"],
        ];
    }

    #[DataProvider('kept')]
    public function test_what_stays_on_the_site_is_served_as_written(string $css): void
    {
        $this->assertSame($css, OperatorCss::served($css));
        $this->assertSame([], OperatorCss::otherHosts($css));
    }

    /** @return array<string, array{string}> */
    public static function emptied(): array
    {
        return [
            'url' => ['a{background:url(https://other.example/a)}'],
            'quoted url' => ["a{background:URL( 'http://other.example/a' )}"],
            'scheme-relative' => ['a{background:url(//other.example/a)}'],
            'backslashes' => ['a{background:url("\\\\\\\\other.example/a")}'],
            'import string' => ['@import "https://other.example/a.css";'],
            'image-set string' => ['a{background:image-set("https://other.example/a" 1x)}'],
            'custom property' => ['a{--x:"https://other.example/a";background:image-set(var(--x) 1x)}'],
            'escaped name' => ['a{background:\\75 r\\6c(https://other.example/a)}'],
            'escaped url' => ['a{background:url(\\68ttps://other.example/a)}'],
            'line break in the url' => ['a{background:url("/\\a/other.example/a")}'],
            'leading control' => ['a{background:url("\\1 https://other.example/a")}'],
            'user info' => ['a{background:url(https://sns.example.test@other.example/a)}'],
            'no slashes' => ['a{background:url(https:other.example/a)}'],
            'nested stylesheet' => ['@import url("data:text/css,@import%20url(//other.example/a)");'],
            'nested stylesheet of another type' => ['@\\69mport /**/ url(data:application/octet-stream,@import%20url(//other.example/a));'],
            'after a namespace' => ['@namespace x{} a{background:url(//other.example/a)}'],
            'after a byte order mark' => ["\u{FEFF}url(x\"){} a{background:url(//other.example/a)} \""],
            'unquoted capitals' => ['a{background:URL(//other.example/a)}'],
            'at-keyword in a value' => ['a{--c:red;background:var(--c,@namespace) url(//other.example/a)}'],
            'escaped at-keyword in a value' => ['a{--c:red;background:var(--c,@\\6e AMESPACE) image-set("//other.example/a" 1x)}'],
            'at-keyword in a nested value' => ['@media all{a{--c:red;background:var(--c,@namespace x) url(//other.example/a)}}'],
            'after an equals sign' => ['a{--c:red;background:var(--c,=url(//other.example/a))}'],
            'data with a fragment' => ['a{filter:url("data:image/svg+xml,//other.example/a#f")}'],
            'data in base64 with a fragment' => ['a{filter:url(data:image/svg+xml;base64,'.base64_encode('//other.example/a').'#f)}'],
            'data in an unknown form with a fragment' => ['a{filter:url(data:image/svg+xml;base64;charset=utf-8,'.base64_encode('<svg/>').'#other.example)}'],
            'data of a font type that names xml' => ['a{filter:url("data:font/xml,//other.example/a#f")}'],
            'data with an entity and a fragment' => ['a{filter:url("data:image/svg+xml,<svg a=\'&#47;/other.example\'/>#f")}'],
            'data with an escaped fragment' => ['a{filter:url(data:image/svg+xml,//other.example/a\\23 f)}'],
            'spaced type' => ['@import url("data: text/css,@import%20url(//other.example/a)");'],
            'after a name that only looks like a url' => ['@url(x ")" {} a{background:url(//other.example/a)} "'],
            'after a hash that only looks like a url' => ['#url(x ")" {} a{background:url(//other.example/a)} "'],
            'after a comment mark in a url' => ['a{b:url(/*);background:url(//other.example/a)} /**/'],
            'after an html comment mark' => ['a{b:<!--url(x");background:url(//other.example/a)} "'],
            'after a broken string' => ["a{b:\"x\n;background:url(//other.example/a)} \""],
            'after a character names no longer take' => ["a{b:\u{A1}url(x\");background:url(//other.example/a)} \""],
            'after a former name character, escaped' => ["a{b:\u{A1}\\75 RL(x\");background:url(//other.example/a)} \""],
            'after an at-sign and a former name character' => ["@\u{A1}url(x\"){} a{background:url(//other.example/a)} \""],
            'after a hash and a former name character' => ["#\u{A1}url(x\"){} a{background:url(//other.example/a)} \""],
            'after two byte order marks' => ["\u{FEFF}\u{FEFF}url(x\"){} a{background:url(//other.example/a)} \""],
            'behind a byte order mark' => ["\u{FEFF}@import '//other.example/a';"],
            'unterminated' => ['a{background:url(//other.example/a'],
        ];
    }

    #[DataProvider('emptied')]
    public function test_a_reference_to_another_host_is_emptied(string $css): void
    {
        $served = OperatorCss::served($css);

        $this->assertStringNotContainsString('other.example', $served);
        $this->assertMatchesRegularExpression('/about:invalid|""|\'\'/', $served);
        $this->assertCount(1, OperatorCss::otherHosts($css));
        $this->assertSame($served, OperatorCss::served($served));
    }

    #[TestWith(["<rect fill='//other.example'/>"])]
    #[TestWith(['<rect fill="//other.example"/>'])]
    #[TestWith(['<rect fill="x:y"/>'])]
    #[TestWith(['<rect fill="&#58;"/>'])]
    #[TestWith(['<rect fill="\5c 3a"/>'])]
    #[TestWith(['<rect fill="あ"/>'])]
    #[TestWith(['<rect xmlns="http://www.w3.org.other.example/"/>'])]
    #[TestWith(["<rect style='fill:url(https:other.example)'/>"])]
    #[TestWith(['<rect style="fill:url(https:other.example)"/>'])]
    #[TestWith(["<rect style='fill:u\\72l'/>"])]
    #[TestWith(['<rect style="a:/"/>'])]
    #[TestWith(["<rect style='a:b;@import'/>"])]
    #[TestWith(["<rect style='a:&#47;'/>"])]
    #[TestWith(["<rect x:style='a:b'/>"])]
    #[TestWith(["<rect style='--u:\"https:other.example\"' mask='image-set(var(--u) 1x)'/>"])]
    #[TestWith(['<rect style="--u:\'https:other.example\'" mask="image-set(var(--u) 1x)"/>'])]
    #[TestWith(['<title>&#47;</title>'])]
    #[TestWith(['<title>あ</title>'])]
    #[TestWith(['<title><style>*{}</style></title>'])]
    #[TestWith(['<text>x</text>'])]
    #[TestWith(["<rect fill='x:y'/>"])]
    #[TestWith(["<rect fill='http://www.w3.org/a'/>"])]
    #[TestWith(["<rect fill='&#58;'/>"])]
    #[TestWith(["<rect fill='\\5c 3a'/>"])]
    #[TestWith(["<rect fill='あ'/>"])]
    #[TestWith(['<rect fill=x/>'])]
    #[TestWith(['<style>*{}</style>'])]
    #[TestWith(["<?xml-stylesheet href='a'?>"])]
    #[TestWith(["<!DOCTYPE svg [<!ENTITY a 'b'>]>"])]
    #[TestWith(['<!-- あ -->'])]
    #[TestWith(["<rect xmlns='http://www.w3.org.other.example/'/>"])]
    #[TestWith(["<rect xmlns='http://wwwxw3.org/'/>"])]
    public function test_an_inline_filter_that_holds_more_than_plain_shapes_is_emptied(string $markup): void
    {
        $svg = "<svg xmlns='http://www.w3.org/2000/svg'>%s<filter id='g'/></svg>";
        $url = static fn (string $body, string $type): string => 'a{filter:url("data:'.$type.','.$body.'#g")}';

        foreach (['image/svg+xml' => rawurlencode(...), 'image/svg+xml;base64' => base64_encode(...)] as $type => $encode) {
            $this->assertSame([], OperatorCss::otherHosts($url($encode(sprintf($svg, "<rect fill='red'/>")), $type)));
            $this->assertCount(1, OperatorCss::otherHosts($url($encode(sprintf($svg, $markup)), $type)));
        }
    }

    #[TestWith(['version="1.0" standalone="no"', true])]
    #[TestWith(["version='1.0' encoding='utf-8'", true])]
    #[TestWith(['version="1.0" encoding="utf-7"', false])]
    #[TestWith(["version='1.0' encoding='utf-7'", false])]
    #[TestWith(['version="1.0" href="yes"', false])]
    public function test_an_inline_filter_may_begin_with_a_plain_declaration_alone(string $declaration, bool $kept): void
    {
        $css = 'a{filter:url(data:image/svg+xml;base64,'.base64_encode("<?xml {$declaration}?><svg xmlns='http://www.w3.org/2000/svg'><filter id='g'/></svg>").'#g)}';

        $this->assertCount($kept ? 0 : 1, OperatorCss::otherHosts($css));
    }

    #[TestWith(['data:image/png,x#g', true])]
    #[TestWith(['data:image/webp;base64,AAAA#g', true])]
    #[TestWith(['data:image/pngx,x#g', false])]
    #[TestWith(['data:image/png+xml,x#g', false])]
    #[TestWith(['data:image/png;a=xml,x#g', false])]
    #[TestWith(['data:text/html,x', false])]
    #[TestWith(['data:text/css,x', false])]
    #[TestWith(['data:,x', false])]
    #[TestWith(['data:application/xhtml+xml,x#g', false])]
    public function test_only_a_picture_or_a_font_is_plain_data(string $url, bool $kept): void
    {
        $this->assertCount($kept ? 0 : 1, OperatorCss::otherHosts("a{background:url({$url})}"));
    }

    #[TestWith(['https://my_sns.example.test', 'https://my_sns.example.test/a.png'])]
    #[TestWith(['https://日本語.jp', 'https://xn--wgv71a119e.jp/a.png'])]
    #[TestWith(['https://xn--wgv71a119e.jp', '//日本語.jp/a.png'])]
    #[TestWith(['http://[::1]:8000', 'http://[::1]:8000/a.png'])]
    public function test_the_site_is_known_by_every_form_of_its_address(string $site, string $url): void
    {
        config(['app.url' => $site]);

        $this->assertSame([], OperatorCss::otherHosts("a{background:url({$url})}"));
        $this->assertSame(['//other.example/a'], OperatorCss::otherHosts('a{background:url(//other.example/a)}'));
    }

    #[TestWith(['https://fass.example.test', 'https://faß.example.test/a.png'])]
    #[TestWith(['https://fass.example.test', 'https://faẞ.example.test/a.png'])]
    #[TestWith(['https://οδος.example.test', 'https://οδοσ.example.test/a.png'])]
    public function test_a_similar_address_is_another_host(string $site, string $url): void
    {
        config(['app.url' => $site]);

        $this->assertSame([$url], OperatorCss::otherHosts("a{background:url({$url})}"));
    }

    public function test_an_emptied_text_prints_nothing(): void
    {
        $this->assertSame('a::after{content:""}', OperatorCss::served('a::after{content:"https://other.example/a"}'));
        $this->assertSame('a{background:url("about:invalid")}', OperatorCss::served('a{background:url("https://other.example/a")}'));
    }

    public function test_only_the_reference_changes(): void
    {
        $this->assertSame(
            '@import "about:invalid"; a{background:url(about:invalid) no-repeat;color:red}',
            OperatorCss::served('@import "//other.example/a"; a{background:url(//other.example/a) no-repeat;color:red}'),
        );
    }

    public function test_raw_html_mode_serves_the_css_as_stored(): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $css = '@import "https://other.example/a.css";';

        $this->assertSame($css, OperatorCss::served($css));
        $this->assertSame([], OperatorCss::otherHosts($css));
    }

    public function test_the_largest_stylesheet_is_split(): void
    {
        foreach (['a{b:c}', '\\', '"', 'url(', '/*', "'\\\n", 'あ'] as $piece) {
            $css = str_repeat($piece, intdiv(65535, strlen($piece)));
            $this->assertNotSame('', OperatorCss::served($css), $piece);
        }
    }
}
