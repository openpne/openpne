<?php

namespace App\Notifications\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Mail\Template\MailTemplate;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\Concerns\TellsOnSiteWithoutMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MfaLoginCodesPausedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use RendersMailTemplate;
    use TellsOnSiteWithoutMail {
        toArray as private told;
    }

    /** @param  string|null  $via  the provider whose account was the first step, null for a password */
    public function __construct(string $locale, private readonly ?string $via = null)
    {
        $this->locale($locale);
    }

    protected function securityEvent(): string
    {
        return isset($this->via) ? 'codes_paused_external' : 'codes_paused';
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->told($notifiable) + (isset($this->via) ? ['name' => $this->via] : []);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mailFromTemplate(MailTemplate::MfaLoginCodesPaused, ['external_only' => ExternalSignInOnly::inForce(), 'provider' => $this->via ?? null]);
    }
}
