<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\TestCase;

/** Bodies made of markup in random order, the same ones at every run. */
class RandomBodyRenderTest extends TestCase
{
    private const PIECES = [
        '*', '**', '_', '~~', '`', '```', "\n```\n", '[', ']', '(', ')', '![', '](', '<', '>', '&', '&amp;', '&lt;', '&#60;', '&#0;', '&colon;', '\\', '|', "\n| a |\n|---|\n",
        '- ', "\n1. ", '# ', '> ', '    ', "\t", "\n", "\n\n", "\r\n", ' ', '"', "'", '=', '/', ':', '.', '日本', '。', '👍', "\u{202e}", "\u{200b}", "\0", "\x1b",
        'http://', 'https://example.com/', 'https://example.com/"onmouseover=alert(1)//', 'javascript:', 'JaVaScRiPt:alert(1)', 'data:text/html,', 'www.', 'user:pw@',
        '<b>', '</b>', '<script>', '</script>', '<img src=x onerror=alert(1)>', '<svg/onload=alert(1)>', '<!--', '-->', '<![CDATA[', '<style>', '<textarea>', '<a href="', '">', '</a>',
        '[x](javascript:alert(1))', '[x](https://example.com "t")', '<javascript:alert(1)>', "\n[r]: javascript:alert(1)\n", '[r]',
        '<op:b>', '</op:b>', '&lt;op:b&gt;', '<op:color code="#ff0000">', '<op:color code="red;x">', '</op:color>', '<op:font size="7" color="\'">', '</op:font>', '<op:', '<op:b onclick="x">', '[i:1]', '<cmd src="',
    ];

    private const ELEMENTS = [
        'p', 'br', 'strong', 'em', 'del', 'code', 'pre', 'blockquote', 'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'span',
    ];

    private const ATTRIBUTES = ['a' => ['href', 'rel', 'target', 'class', 'data-new-tab-notice'], 'span' => ['class', 'style', 'data-new-tab-notice'], 'ol' => ['start']];

    #[DataProvider('formats')]
    public function test_only_known_markup_comes_out_and_it_ends_where_the_body_does(BodyFormat $format): void
    {
        $random = new Randomizer(new Mt19937(1));
        for ($round = 0; $round < 1500; $round++) {
            $body = '';
            foreach (range(1, $random->getInt(1, 14)) as $_) {
                $body .= self::PIECES[$random->getInt(0, count(self::PIECES) - 1)];
            }
            $html = BodyRenderer::render($body, $format)->toHtml();
            $told = "round {$round}: ".json_encode($body, JSON_UNESCAPED_UNICODE)."\n{$html}";

            $page = HTMLDocument::createFromString("<!DOCTYPE html><body><section>{$html}</section><i></i>", LIBXML_NOERROR, 'UTF-8');
            $this->assertSame('SECTION,I', implode(',', array_map(static fn ($element) => $element->tagName, iterator_to_array($page->body->children))), $told);
            foreach ($page->querySelectorAll('section *') as $element) {
                $this->assertContains($element->localName, self::ELEMENTS, $told);
                foreach ($element->attributes as $attribute) {
                    $this->assertContains($attribute->name, self::ATTRIBUTES[$element->localName] ?? [], $told);
                }
                if ($element->hasAttribute('href')) {
                    $this->assertMatchesRegularExpression('~^https?://~i', $element->getAttribute('href'), $told);
                }
            }
        }
    }

    /** @return array<string, array{BodyFormat}> */
    public static function formats(): array
    {
        return array_column(array_map(static fn (BodyFormat $format): array => [$format->value, [$format]], BodyFormat::cases()), 1, 0);
    }
}
