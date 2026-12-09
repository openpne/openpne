<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PublisherTranslationOverridesTest extends TestCase
{
    /**
     * Publisher-managed values the app keeps instead of laravel-lang's; `composer lang-update` overwrites them
     * with laravel-lang's, so put them back by hand (docs/internals/i18n.md, "Ownership: publisher-managed vs app-authored").
     *
     * @return list<array{string, string, string}>
     */
    public static function overrides(): array
    {
        return [
            ['ja/actions.php', 'choose_file', 'ファイルの選択'],
            ['ja/actions.php', 'impersonate', 'なりすます'],
            ['ja/actions.php', 'named.edit', ':nameを編集'],
            ['ja/actions.php', 'named.view', ':nameを閲覧'],
            ['ja/actions.php', 'new', '新規'],
            ['ja/actions.php', 'no', 'いいえ'],
            ['ja/actions.php', 'view', '閲覧'],
            ['ja/actions.php', 'yes', 'はい'],
            ['ja/http-statuses.php', '100', '継続'],
            ['ja/http-statuses.php', '200', '成功'],
            ['ja/http-statuses.php', '401', '認証が必要'],
            ['ja/http-statuses.php', '402', '支払いが必要'],
            ['ja/validation.php', 'active_url', ':attributeは、有効なURLではありません。'],
            ['ja/validation.php', 'not_regex', ':attributeの形式が正しくありません。'],
            ['ja/validation.php', 'attributes.name', '名前'],
        ];
    }

    #[DataProvider('overrides')]
    public function test_the_app_value_is_still_in_place(string $file, string $key, string $value): void
    {
        $node = require dirname(__DIR__, 2).'/lang/'.$file;
        foreach (explode('.', $key) as $segment) {
            $node = $node[$segment] ?? null;
        }

        $this->assertSame($value, $node, "lang/{$file} '{$key}' lost the app's value; restore it after composer lang-update.");
    }
}
