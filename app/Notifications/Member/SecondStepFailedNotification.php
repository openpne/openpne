<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\SecondStepNotice;
use App\Features\Member\MemberConfigCategory;
use App\Mail\Template\MailTemplate;
use App\Notifications\Concerns\HoldsAddress;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\Concerns\TellsOnSiteWithoutMail;
use App\Notifications\HeldAddress;
use App\Support\LocalizedDate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class SecondStepFailedNotification extends Notification implements HeldAddress, ShouldQueue
{
    use HoldsAddress;
    use Queueable;
    use RendersMailTemplate;
    use TellsOnSiteWithoutMail {
        toArray as private told;
    }

    /**
     * @param  string|null  $device  null when the user agent names nothing known
     * @param  string|null  $via  the provider whose account was the first step, null for a password
     */
    public function __construct(
        public readonly int $at,
        public readonly ?string $device,
        string $locale,
        public readonly ?int $member = null,
        public readonly ?string $via = null,
    ) {
        $this->locale($locale);
    }

    /** After the last try, in a worker or once the response is out. */
    public function failed(): void
    {
        // Unset in a job queued before it existed.
        if (isset($this->member)) {
            SecondStepNotice::retrySoon($this->member, isset($this->via));
        }
    }

    protected function securityEvent(): string
    {
        return isset($this->via) ? 'second_step_failed_external' : 'second_step_failed';
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return $this->told($notifiable) + (isset($this->via) ? ['name' => $this->via] : []);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $timezone = (string) config('app.timezone');

        return $this->mailFromTemplate(MailTemplate::SecondStepFailed, [
            'external_only' => ExternalSignInOnly::inForce(),
            'login' => [
                'at' => LocalizedDate::dateTime(Carbon::createFromTimestamp($this->at, $timezone))." ({$timezone})",
                'device' => $this->device ?? __('Unknown device'),
            ],
            'provider' => $this->via ?? null,
            'password_url' => MemberConfigCategory::passwordUrl(),
            'reset_url' => route('password.request'),
        ]);
    }
}
