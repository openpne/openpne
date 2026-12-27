<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/** Database only, and with no kind of the catalog: a member cannot turn it off. */
class ProfileEditedByAdministratorNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const string KIND = 'profile_edited_by_administrator';

    /** @param  list<int>  $profileIds  the items changed, never what they held */
    public function __construct(public readonly array $profileIds) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['kind' => self::KIND, 'profile_ids' => $this->profileIds];
    }
}
