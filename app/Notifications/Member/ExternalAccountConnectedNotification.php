<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Mail\Template\MailTemplate;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\Concerns\TellsOnSiteWithoutMail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ExternalAccountConnectedNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use RendersMailTemplate;
    use TellsOnSiteWithoutMail {
        toArray as private told;
    }

    public function __construct(private readonly string $provider, string $locale, private readonly bool $byAddress = false)
    {
        $this->locale($locale);
    }

    protected function securityEvent(): string
    {
        return $this->byAddress ? 'external_connected_by_address' : 'external_connected';
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->told($notifiable) + ['name' => $this->provider];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return $this->mailFromTemplate(MailTemplate::ExternalAccountConnected, ['external_only' => ExternalSignInOnly::inForce(), 'config_url' => route('member.config'), 'provider' => $this->provider, 'by_address' => $this->byAddress, 'reset_url' => route('password.request')]);
    }
}
