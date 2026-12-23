<?php

namespace Tests\Unit\Support;

use App\Support\CjkEmphasisParser;
use App\Support\MarkdownText;
use App\Support\MarkSeparatorParser;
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

    public function test_bold_quoted_inside_bold_stays_inside(): void
    {
        $this->assertSame(
            '<p><strong>彼は“<strong>重要</strong>”と言った</strong></p>',
            trim(MarkdownText::render('**彼は“**重要**”と言った**')->toHtml()),
        );
    }

    public function test_the_separator_leaves_nothing_in_text_drawn_from_a_body(): void
    {
        $body = '東京'.MarkSeparatorParser::SEPARATOR.'**。だ**';

        $this->assertSame('東京。だ', MarkdownText::excerpt($body));
        $this->assertSame('東京。だ', MarkdownText::plainText($body));
        $this->assertStringContainsString(
            "const MARK_SEPARATOR = '".MarkSeparatorParser::SEPARATOR."';",
            (string) file_get_contents(resource_path('js/components/compose/emphasis-delimiters.ts')),
        );
    }

    #[DataProvider('characterClasses')]
    public function test_the_editor_and_the_server_test_the_same_characters(string $name): void
    {
        $editor = (string) file_get_contents(resource_path('js/components/compose/emphasis-delimiters.ts'));
        $this->assertSame(1, preg_match("~^const {$name} = /\\^(\\[.+\\])\\\$/u;$~m", $editor, $match));

        $this->assertSame(
            '/^'.str_replace('\u{', '\x{', $match[1]).'/u',
            (new \ReflectionClassConstant(CjkEmphasisParser::class, $name))->getValue(),
        );
    }

    /**
     * @return list<array{string}>
     */
    public static function characterClasses(): array
    {
        return [['CJK'], ['NEVER_STARTS_BOLD'], ['NEVER_ENDS_BOLD']];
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
