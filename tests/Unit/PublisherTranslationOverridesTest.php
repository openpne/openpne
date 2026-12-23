<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PublisherTranslationOverridesTest extends TestCase
{
    /**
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
            ['ja/auth.php', 'failed', 'ログインできませんでした。メールアドレスとパスワードを確かめてください。'],
            ['ja/auth.php', 'throttle', 'ログインの試行回数が多すぎます。:seconds秒後にお試しください。'],
            ['ja/http-statuses.php', '100', '継続'],
            ['ja/http-statuses.php', '200', '成功'],
            ['ja/http-statuses.php', '401', '認証が必要'],
            ['ja/http-statuses.php', '402', '支払いが必要'],
            ['ja/http-statuses.php', '226', 'IM使用済み'],
            ['ja/passwords.php', 'token', 'このリンクは使えません。もう一度、パスワードの再設定を申し込んでください。'],
            ['en/passwords.php', 'token', 'This link can no longer be used. Please ask for a password reset again.'],
            ['ja/validation.php', 'active_url', ':attributeは、有効なURLではありません。'],
            ['ja/validation.php', 'not_regex', ':attributeの形式が正しくありません。'],
            ['ja/validation.php', 'attributes.name', '名前'],
            ['ja/validation.php', 'attributes.email', 'メールアドレス'],
            ['ja/validation.php', 'attributes.subject', '件名'],
            ['ja/validation.php', 'confirmed', ':attribute項目の入力と確認用の入力が一致しません。'],
            ['ja/validation.php', 'extensions', ':attributeには、次のいずれかの拡張子が必要です: :values'],
            ['ja/validation.php', 'list', ':attributeフィールドはリストでなければなりません。'],
            ['ja/validation.php', 'unique', '指定の:attributeはすでに使用されています。'],
            ['ja/validation.php', 'uploaded', ':attributeのアップロードに失敗しました。ファイルが大きすぎる可能性があります。'],
            ['en/validation.php', 'uploaded', 'The :attribute failed to upload. The file may be too large.'],
            ['ja/validation.php', 'missing', ':attributeを入力する必要はありません。'],
            ['ja/validation.php', 'missing_if', ':otherが:valueの場合、:attributeを入力する必要はありません。'],
            ['ja/validation.php', 'missing_unless', ':otherが:valueでない限り、:attributeを入力する必要はありません。'],
            ['ja/validation.php', 'missing_with', ':valuesが存在する場合、:attributeを入力する必要はありません。'],
            ['ja/validation.php', 'missing_with_all', ':valuesが存在する場合、:attributeを入力する必要はありません。'],
            ['ja/validation.php', 'present_if', ':otherが:valueの場合、:attributeが存在する必要があります。'],
            ['ja/validation.php', 'present_unless', ':otherが:valueでない限り、:attributeが存在する必要があります。'],
            ['ja/validation.php', 'present_with', ':valuesが存在する場合は、:attributeも存在する必要があります。'],
            ['ja/validation.php', 'present_with_all', ':valuesが存在する場合は、:attributeが存在する必要があります。'],
            ['ja/validation.php', 'prohibited_if_accepted', ':otherが承認された場合、:attribute項目への入力は禁止されています。'],
            ['ja/validation.php', 'prohibited_if_declined', ':otherが拒否された場合、:attribute項目への入力は禁止されています。'],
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
