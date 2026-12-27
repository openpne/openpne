<?php

namespace Tests\Unit\Support;

use App\Support\MarkdownText;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EditorBlockSavesTest extends TestCase
{
    /**
     * The editor's side of each row, from the typed blocks or the opened Markdown to `saved`, is
     * checked by resources/js/components/compose/round-trip.test.ts.
     */
    #[DataProvider('saves')]
    public function test_the_server_shows_the_blocks_the_rich_editor_saved(string $saved, string $html): void
    {
        $this->assertSame($html, trim(MarkdownText::render($saved)->toHtml()));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function saves(): array
    {
        $rows = json_decode((string) file_get_contents(dirname(__DIR__, 3).'/resources/js/components/compose/block-saves.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_column(array_map(fn (array $row) => [$row['name'], [$row['saved'], $row['html']]], $rows), 1, 0);
    }
}
