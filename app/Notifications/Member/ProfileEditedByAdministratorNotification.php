<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use Illuminate\Notifications\Notification;

/** On the site alone, never by mail, and no kind of the catalog: the member cannot turn it off (docs/internals/member-profile.md, "Edits by an administrator"). */
class ProfileEditedByAdministratorNotification extends Notification
{
    public const string KIND = 'profile_edited_by_administrator';

    /**
     * @param  array{nickname: bool, fields: list<array{ja_JP: string, en: string}>}  $changed
     * @param  int|null  $aiAccountId  the AI account of the reader's that was edited; null for the reader's own profile
     */
    public function __construct(public readonly array $changed, public readonly ?int $aiAccountId = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['kind' => self::KIND, 'ai_account_id' => $this->aiAccountId, ...$this->changed];
    }
}
