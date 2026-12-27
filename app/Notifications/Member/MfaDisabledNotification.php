<?php

namespace App\Notifications\Member;

use App\Mail\Template\MailTemplate;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\Concerns\TellsOnSiteWithoutMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Only a live factor's removal is announced, so each caller gates on what it removed
 * (docs/internals/notifications.md, "Gating flow").
 */
class MfaDisabledNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use RendersMailTemplate;
    use TellsOnSiteWithoutMail;

    public function __construct(string $locale)
    {
        $this->locale($locale);
    }

    protected function securityEvent(): string
    {
        return 'app_removed';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mailFromTemplate(MailTemplate::MfaDisabled);
    }
}
