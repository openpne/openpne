<?php

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EditorEmphasisSavesTest extends TestCase
{
    /**
     * The editor's side of each row, from opened Markdown or marked text to `saved`, is checked by
     * resources/js/components/compose/round-trip.test.ts.
     */
    #[DataProvider('saves')]
    public function test_the_server_shows_the_emphasis_the_rich_editor_opened_and_saved(string $saved, string $html, ?string $open): void
    {
        $this->assertSame($html, trim(MarkdownText::render($saved)->toHtml()));

        if ($open !== null) {
            $this->assertSame($html, trim(MarkdownText::render($open)->toHtml()));
        }
    }

    /**
     * @return array<string, array{string, string, ?string}>
     */
    public static function saves(): array
    {
        $rows = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/js/components/compose/emphasis-saves.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_column(array_map(fn (array $row) => [$row['name'], [$row['saved'], $row['html'], $row['open'] ?? null]], $rows), 1, 0);
    }
}
