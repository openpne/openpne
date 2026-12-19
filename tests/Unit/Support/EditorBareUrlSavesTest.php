<?php

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EditorBareUrlSavesTest extends TestCase
{
    /**
     * @param  list<string>  $urls
     */
    #[DataProvider('saves')]
    public function test_links_what_the_rich_editor_saves_where_the_original_text_pointed(string $saved, array $urls, string $text, ?string $typed, bool $typedDiffersFromMarkdown, bool $linkedAfterEscapedMarker): void
    {
        $this->assertSame($urls, MarkdownText::urls($saved));
        $this->assertSame($text, self::shownText($saved));
        if ($typed === null) {
            return;
        }

        $this->assertSame(trim((string) preg_replace("/\n+/", "\n", $typed)), $text);
        if ($typedDiffersFromMarkdown) {
            // Typed `&name;` is text the server shows as typed, not an entity, so only the link's authority is kept.
            $authority = fn (string $url) => parse_url($url, PHP_URL_HOST).':'.parse_url($url, PHP_URL_PORT);
            foreach ($urls as $url) {
                $this->assertContains($authority($url), array_map($authority, MarkdownText::urls($typed)));
            }
        } elseif ($linkedAfterEscapedMarker) {
            // An escaped `*` `_` `~` ends the range the server shortened, so a URL typed after it is linked as typed.
            $this->assertSame(MarkdownText::urls($typed), array_values(array_intersect($urls, MarkdownText::urls($typed))));
            foreach ($urls as $url) {
                $this->assertStringContainsString($url, $typed);
            }
        } else {
            $this->assertSame(MarkdownText::urls($typed), $urls);
        }
    }

    public function test_the_editor_reads_a_bare_url_with_leagues_current_pattern(): void
    {
        $module = (string) file_get_contents(dirname(__DIR__, 3).'/resources/js/components/compose/league-url.ts');
        preg_match('/String\.raw`(.*?)`;/s', $module, $copy);

        $this->assertSame((new \ReflectionClassConstant(UrlAutolinkParser::class, 'REGEX'))->getValue(), $copy[1] ?? null);
    }

    private static function shownText(string $markdown): string
    {
        $html = MarkdownText::render($markdown)->toHtml();

        return trim(html_entity_decode(strip_tags((string) preg_replace('~<span class="sr-only"[^>]*></span>~', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * The editor's side of each row is checked by resources/js/components/compose/round-trip.test.ts.
     *
     * @return array<string, array{string, list<string>, string, ?string, bool, bool}>
     */
    public static function saves(): array
    {
        $rows = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/js/components/compose/bare-url-saves.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_column(array_map(fn (array $row) => [$row['name'], [$row['saved'], $row['urls'], $row['text'], $row['typed'] ?? null, $row['typedDiffersFromMarkdown'] ?? false, $row['linkedAfterEscapedMarker'] ?? false]], $rows), 1, 0);
    }
}
