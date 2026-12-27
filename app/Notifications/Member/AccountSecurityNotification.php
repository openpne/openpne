<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use Illuminate\Notifications\Notification;

/** What no mail tells, whether or not one reaches the member. */
class AccountSecurityNotification extends Notification
{
    /** @param  string  $reason  one of those NotificationKindLabel::accountSecurity() knows */
    public function __construct(private readonly string $reason, private readonly ?string $device = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array{kind: string, reason: string, device: string|null} */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'account_security', 'reason' => $this->reason, 'device' => $this->device];
    }
}
