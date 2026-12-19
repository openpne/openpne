<?php

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EditorBareUrlSavesTest extends TestCase
{
    /**
     * @param  list<string>  $urls
     */
    #[DataProvider('saves')]
    public function test_links_what_the_rich_editor_saves_where_the_original_text_pointed(string $saved, array $urls, string $text): void
    {
        $html = MarkdownText::render($saved)->toHtml();

        $this->assertSame($urls, MarkdownText::urls($saved));
        $this->assertSame($text, trim(html_entity_decode(strip_tags(preg_replace('~<span class="sr-only"[^>]*></span>~', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * The editor's side of each row is checked by resources/js/components/compose/round-trip.test.ts.
     *
     * @return array<string, array{string, list<string>, string}>
     */
    public static function saves(): array
    {
        $rows = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/js/components/compose/bare-url-saves.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_column(array_map(fn (array $row) => [$row['name'], [$row['saved'], $row['urls'], $row['text']]], $rows), 1, 0);
    }
}
