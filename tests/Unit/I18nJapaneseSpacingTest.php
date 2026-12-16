<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Commands\CheckTranslationsCommand as Cmd;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class I18nJapaneseSpacingTest extends TestCase
{
    /** @param  list<string>  $expected */
    #[DataProvider('strings')]
    public function test_a_space_between_japanese_and_ascii_is_named(string $text, array $expected): void
    {
        $this->assertSame($expected, Cmd::japaneseSpacingViolations($text));
    }

    /** @return array<string, array{string, list<string>}> */
    public static function strings(): array
    {
        return [
            'a word after' => ['カスタム CSS', ['ム C']],
            'a word before' => ['CSS をコピー', ['S を']],
            'a digit' => ['ほか 1 件', ['か 1', '1 件']],
            'a parameter after' => ['ほか :count件', ['か :c']],
            'a parameter before' => [':name さん', ['e さ']],
            'a term placeholder before' => ['%community% の設定', ['%community% の']],
            'a mail template variable' => ['{{ member.name }} さん', ['}} さ']],
            'a term placeholder before ascii' => ['%community% ID', ['%community% I']],
            'ascii before a term placeholder' => ['ID %community%', ['D %community%']],
            'a middle dot' => ['iPhone ・ iPad', []],
            'a no-break space' => ["カスタム\u{00A0}CSS", ["ム\u{00A0}C"]],
            'no space' => [':nameさんの%community%', []],
            'between ascii words' => ['10 MB まで', ['B ま']],
            'a symbol after' => ['/ で始まるパス', []],
            'a symbol before' => ['http(s):// のURL', []],
            'a colon in prose' => ['HTML挿入: <head>', []],
            'a wave dash' => [':from 〜 :toの投稿', []],
            'a bracket' => ['【{{ op_config.sns_name }}】 {{ author }}さん', []],
            'a percent sign' => ['50% オフ', []],
        ];
    }

    public function test_an_allowlist_entry_that_names_no_spaced_string_is_stale(): void
    {
        $sources = [
            'lang/ja.json Kept' => '色は #2563eb のような',
            'lang/ja.json Joined' => 'URLをコピー',
        ];

        $this->assertSame(
            ['lang/ja.json Joined', 'lang/ja.json Gone'],
            Cmd::staleSpacingAllowlistEntries($sources, ['lang/ja.json Kept', 'lang/ja.json Joined', 'lang/ja.json Gone']),
        );
    }
}
