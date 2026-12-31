<?php

declare(strict_types=1);

namespace App\Mail\Template;

/**
 * Bodies are read verbatim from `resources/mail-templates/{locale}/{key}.twig`. An OpenPNE 3-origin
 * template carries that project's `sample:` text (`OpenPNE3/lib/config/config/mail_template.yml`), except
 * that `email-change-confirm` describes the page its link opens, which asks for no password,
 * `diary-posted` and `direct-message-received` quote the linked content, the latter's subject names
 * the sender, and ja drops the space beside a variable (docs/internals/i18n.md, "Japanese wording").
 */
final class MailTemplateDefaults
{
    /** @var array<string, array{en: ?string, ja: ?string}> */
    private const SUBJECTS = [
        'registration-link' => [
            'en' => '{{ op_config.sns_name }} Letter of invitation',
            'ja' => '{{ op_config.sns_name }}招待状',
        ],
        'email-change-confirm' => [
            'en' => 'Information of a mail address change page',
            'ja' => 'メールアドレス変更ページのお知らせ',
        ],
        'friend-accepted' => [
            'en' => '{{ member.name }} accepted your {{ op_term.friend }} link request',
            'ja' => '{{ member.name }}さんがあなたの{{ op_term.friend }}リンクリクエストを承認しました',
        ],
        'password-reset' => [
            'en' => 'Reset your password',
            'ja' => 'パスワードのリセット',
        ],
        'email-change-notice' => [
            'en' => 'Your email address change was requested',
            'ja' => 'メールアドレス変更のリクエストを受け付けました',
        ],
        'email-changed-by-operator' => [
            'en' => 'Your email address was changed',
            'ja' => '登録メールアドレスが変更されました',
        ],
        'friend-requested' => [
            'en' => 'You have a new {{ op_term.friend }} request',
            'ja' => '{{ op_term.friend }}リクエストが届きました',
        ],
        'direct-message-received' => [
            'en' => '{{ member.name }} sent you a message',
            'ja' => '{{ member.name }}さんからメッセージが届きました',
        ],
        'diary-comment' => [
            'en' => 'New comment on "{{ diary_title }}"',
            'ja' => '【{{ op_config.sns_name }}】新着日記コメント「{{ diary_title }}」',
        ],
        'diary-posted' => [
            'en' => 'New diary from {{ member_name }}: "{{ diary_title }}"',
            'ja' => '【{{ op_config.sns_name }}】新着日記「{{ diary_title }}」',
        ],
        'timeline-mention' => [
            'en' => '{{ member_name }} mentioned you',
            'ja' => '【{{ op_config.sns_name }}】{{ member_name }}さんからのメンション',
        ],
        'group-talk-mention' => [
            'en' => '{{ member_name }} mentioned you in {{ community_name }}',
            'ja' => '【{{ op_config.sns_name }}】{{ community_name }}で{{ member_name }}さんからのメンション',
        ],
        'group-talk-reply' => [
            'en' => '{{ member_name }} replied to you in {{ community_name }}',
            'ja' => '【{{ op_config.sns_name }}】{{ community_name }}で{{ member_name }}さんからの返信',
        ],
        'group-talk-message' => [
            'en' => '{{ member_name }} posted in {{ community_name }}',
            'ja' => '【{{ op_config.sns_name }}】{{ community_name }}のトークに{{ member_name }}さんが投稿',
        ],
        'timeline-posting' => [
            'en' => 'New {{ op_term.activity }} post from {{ member_name }}',
            // The OpenPNE 3 extension's sample, byte for byte — including the space after 】.
            'ja' => '【{{ op_config.sns_name }}】 {{ author }}さんのタイムライン投稿',
        ],
        'group-posting' => [
            'en' => '[{{ op_config.sns_name }}] {{ community_name }} {{ topic_name }}',
            'ja' => '【{{ op_config.sns_name }}】{{ community_name }} {{ topic_name }}',
        ],
        'group-event-arrangements-changed' => [
            'en' => '[{{ op_config.sns_name }}] Date or place changed: {{ event_name }}',
            'ja' => '【{{ op_config.sns_name }}】イベントの日時・場所の変更「{{ event_name }}」',
        ],
        'group-event-participation' => [
            'en' => '[{{ op_config.sns_name }}] Participants changed: {{ event_name }}',
            'ja' => '【{{ op_config.sns_name }}】イベントの参加者の変更「{{ event_name }}」',
        ],
        'group-event-place-given' => [
            'en' => '[{{ op_config.sns_name }}] You are taking part: {{ event_name }}',
            'ja' => '【{{ op_config.sns_name }}】キャンセル待ちから参加になりました「{{ event_name }}」',
        ],
        'group-join' => [
            'en' => '{{ new_member.name }} registered your {{ op_term.community }}, {{ community.name }}',
            'ja' => '{{ new_member.name }}さんがあなたの{{ op_term.community }}に参加しました',
        ],
        'group-join-request' => [
            'en' => '{{ member.name }} asked to join your {{ op_term.community }}, {{ community.name }}',
            'ja' => '{{ member.name }}さんからあなたの{{ op_term.community }}に参加申請が届きました',
        ],
        'group-join-approved' => [
            'en' => 'You are now a member of {{ community.name }}',
            'ja' => '{{ community.name }}{{ op_term.community }}への参加が承認されました',
        ],
        'registration-complete' => [
            'en' => 'Information of the completion of registration',
            'ja' => '登録完了のお知らせ',
        ],
        'withdrawal-complete' => [
            'en' => 'Your leaving process was finished',
            'ja' => '退会手続きが完了しました',
        ],
        'withdrawal-admin-notice' => [
            'en' => 'A member has withdrawn from {{ op_config.sns_name }}',
            'ja' => '{{ op_config.sns_name }}からメンバーが退会しました',
        ],
        'member-capacity-request' => [
            'en' => 'Request for more member capacity',
            'ja' => 'メンバー枠追加リクエスト',
        ],
        'password-changed' => [
            'en' => 'Your password was changed',
            'ja' => 'パスワードが変更されました',
        ],
        'mfa-enabled' => [
            'en' => 'An authenticator app was set up',
            'ja' => '認証アプリが設定されました',
        ],
        'mfa-disabled' => [
            'en' => 'Your two-factor authentication changed',
            'ja' => '2要素認証の設定が変わりました',
        ],
        'passkey-registered' => [
            'en' => 'A passkey was added to your account',
            'ja' => 'パスキーが登録されました',
        ],
        'passkey-removed' => [
            'en' => 'A passkey was removed from your account',
            'ja' => 'パスキーが削除されました',
        ],
        'external-account-connected' => [
            'en' => 'Your {{ provider }} account was connected',
            'ja' => '{{ provider }}のアカウントが接続されました',
        ],
        'second-factor-undone' => [
            'en' => 'A registration on your account was cancelled',
            'ja' => '登録が取り消されました',
        ],
        'mfa-codes-paused' => [
            'en' => 'Authenticator app codes are paused for your account',
            'ja' => '認証アプリのコードでの確認を一時停止しました',
        ],
        'mfa-login-codes-paused' => [
            'en' => 'Authenticator app codes are paused for signing in',
            'ja' => 'ログインでの認証アプリのコードを一時停止しました',
        ],
        'new-browser-login' => [
            'en' => 'Your account was signed in to',
            'ja' => 'ログインのお知らせ',
        ],
        'second-step-failed' => [
            'en' => 'Your password was entered but two-factor authentication failed',
            'ja' => '正しいパスワードの入力後、2要素認証に失敗したログインがありました',
        ],
        'signature' => [
            'en' => null,
            'ja' => null,
        ],
    ];

    /**
     * @return array<string, array{ja: array{subject: ?string, body: string}, en: array{subject: ?string, body: string}}>
     */
    public static function all(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }

        $out = [];
        foreach (self::SUBJECTS as $key => $subjects) {
            $out[$key] = [
                'en' => ['subject' => $subjects['en'], 'body' => self::body($key, 'en')],
                'ja' => ['subject' => $subjects['ja'], 'body' => self::body($key, 'ja')],
            ];
        }

        return $cache = $out;
    }

    private static function body(string $key, string $locale): string
    {
        // Resolved relative to the package root rather than via resource_path(), so the registry works
        // without booting the framework.
        $path = dirname(__DIR__, 3)."/resources/mail-templates/{$locale}/{$key}.twig";

        // Only the file's single trailing newline is trimmed; interior blank lines are part of the wording.
        return rtrim((string) file_get_contents($path), "\n");
    }
}
