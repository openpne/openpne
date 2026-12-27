<?php

declare(strict_types=1);

namespace App\Notifications\Concerns;

use App\Models\Member;

/** A mail about the security of an account, told in the member's own notifications when no mail reaches them. */
trait TellsOnSiteWithoutMail
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof Member && ! $notifiable->isReachedByMail() ? ['database'] : ['mail'];
    }

    /** @return array{kind: string, reason: string, device: string|null} */
    public function toArray(object $notifiable): array
    {
        return ['kind' => 'account_security', 'reason' => $this->securityEvent(), 'device' => $this->device ?? null];
    }

    /** One of the reasons NotificationKindLabel::accountSecurity() knows. */
    abstract protected function securityEvent(): string;
}
