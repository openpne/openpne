<?php

namespace App\Notifications\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Mail\Template\MailTemplate;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\Concerns\TellsOnSiteWithoutMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent to the address read with the registration, as an on-demand notifiable: the link speaks for that mailbox. */
class PasskeyRegisteredNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;
    use RendersMailTemplate;
    use TellsOnSiteWithoutMail;

    public function __construct(public readonly string $rawUndoToken, string $locale)
    {
        $this->locale($locale);
    }

    protected function securityEvent(): string
    {
        return 'passkey_added';
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mailFromTemplate(MailTemplate::PasskeyRegistered, [
            'external_only' => ExternalSignInOnly::inForce(),
            // Unset in a job queued before it existed.
            'undo_url' => isset($this->rawUndoToken) ? route('member.second-factor.undo', ['token' => $this->rawUndoToken]) : null,
        ]);
    }
}
