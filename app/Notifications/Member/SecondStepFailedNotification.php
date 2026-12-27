<?php

declare(strict_types=1);

namespace App\Notifications\Member;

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
    use TellsOnSiteWithoutMail;

    /** @param  string|null  $device  null when the user agent names nothing known */
    public function __construct(
        public readonly int $at,
        public readonly ?string $device,
        string $locale,
        public readonly ?int $member = null,
    ) {
        $this->locale($locale);
    }

    /** After the last try, in a worker or once the response is out. */
    public function failed(): void
    {
        // Unset in a job queued before it existed.
        if (isset($this->member)) {
            SecondStepNotice::retrySoon($this->member);
        }
    }

    protected function securityEvent(): string
    {
        return 'second_step_failed';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $timezone = (string) config('app.timezone');

        return $this->mailFromTemplate(MailTemplate::SecondStepFailed, [
            'login' => [
                'at' => LocalizedDate::dateTime(Carbon::createFromTimestamp($this->at, $timezone))." ({$timezone})",
                'device' => $this->device ?? __('Unknown device'),
            ],
            'password_url' => MemberConfigCategory::passwordUrl(),
            'reset_url' => route('password.request'),
        ]);
    }
}
