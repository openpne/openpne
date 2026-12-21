<?php

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EditorBareUrlSavesTest extends TestCase
{
    /**
     * The editor's side of each row, from typed text or opened Markdown to `saved`, is checked by
     * resources/js/components/compose/round-trip.test.ts.
     *
     * @param  list<string>  $urls
     */
    #[DataProvider('saves')]
    public function test_the_server_shows_what_the_rich_editor_saved_as_it_was_typed_or_opened(string $saved, array $urls, string $text, ?string $typed, ?string $open): void
    {
        $this->assertSame($urls, MarkdownText::urls($saved));
        $this->assertSame($text, self::shownText($saved));

        if ($typed !== null) {
            $this->assertSame(trim((string) preg_replace("/\n+/", "\n", $typed)), $text);
        }
        if ($open !== null) {
            $this->assertSame($urls, MarkdownText::urls($open));
            $this->assertSame($text, self::shownText($open));
        }
    }

    private static function shownText(string $markdown): string
    {
        $html = MarkdownText::render($markdown)->toHtml();

        return trim(html_entity_decode(strip_tags((string) preg_replace('~<span class="sr-only"[^>]*></span>~', '', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /**
     * @return array<string, array{string, list<string>, string, ?string, ?string}>
     */
    public static function saves(): array
    {
        $rows = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/js/components/compose/bare-url-saves.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_column(array_map(fn (array $row) => [$row['name'], [$row['saved'], $row['urls'], $row['text'], $row['typed'] ?? null, $row['open'] ?? null]], $rows), 1, 0);
    }
}
