<?php

namespace App\Notifications\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Features\Member\ExternalAccounts;
use App\Mail\Template\MailTemplate;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\Concerns\TellsOnSiteWithoutMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MfaCodesPausedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use RendersMailTemplate;
    use TellsOnSiteWithoutMail {
        toArray as private told;
    }

    public function __construct(string $locale)
    {
        $this->locale($locale);
    }

    protected function securityEvent(): string
    {
        return 'codes_paused';
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $providers = ExternalAccounts::inPlaceOfPassword($notifiable);

        return ($providers === null ? [] : ['reason' => 'codes_paused_external', 'name' => $providers]) + $this->told($notifiable);
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mailFromTemplate(MailTemplate::MfaCodesPaused, ['external_only' => ExternalSignInOnly::inForce(), 'config_url' => route('member.config'), 'provider' => ExternalAccounts::inPlaceOfPassword($notifiable)]);
    }
}
