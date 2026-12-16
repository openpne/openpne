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
            'a word after' => ['カスタム CSS', ['ム CSS']],
            'a word before' => ['CSS をコピー', ['SS をコ']],
            'a digit' => ['ほか 1 件', ['か 1 件']],
            'a parameter after' => ['ほか :count件', ['か :co']],
            'a parameter before' => [':name さん', ['me さん']],
            'a term placeholder before' => ['%community% の設定', ['y% の設']],
            'a mail template variable' => ['{{ member.name }} さん', ['}} さん']],
            'a no-break space' => ["カスタム\u{00A0}CSS", ["ム\u{00A0}CSS"]],
            'no space' => [':nameさんの%community%', []],
            'between ascii words' => ['10 MB まで', ['MB まで']],
            'a symbol after' => ['/ で始まるパス', []],
            'a symbol before' => ['http(s):// の URL', []],
            'a colon in prose' => ['HTML挿入: <head>', []],
            'a wave dash' => [':from 〜 :toの投稿', []],
            'a bracket' => ['【{{ op_config.sns_name }}】 {{ author }}さん', []],
            'a percent sign' => ['50% オフ', []],
        ];
    }
}
