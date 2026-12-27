<?php

namespace App\Notifications\Member;

use App\Auth\KnownBrowsers;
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

/**
 * No one-click revert: the path for an unexpected change is a password reset.
 */
class PasswordChangedNotification extends Notification implements HeldAddress, ShouldQueue
{
    use HoldsAddress;
    use Queueable;
    use RendersMailTemplate;
    use TellsOnSiteWithoutMail;

    /**
     * @param  string|null  $device  null when the user agent names nothing known
     * @param  array{int, int}|null  $reset  the member and generation of a reset, whose next sign-in this mail stands for
     */
    public function __construct(
        string $locale,
        public readonly ?int $at = null,
        public readonly ?string $device = null,
        public readonly ?array $reset = null,
    ) {
        $this->locale($locale);
    }

    /** After the last try, in a worker or once the response is out. */
    public function failed(): void
    {
        // Unset in a job queued before it existed.
        if (isset($this->reset)) {
            KnownBrowsers::resetUntold(...$this->reset);
        }
    }

    protected function securityEvent(): string
    {
        return 'password_changed';
    }

    public function toMail(object $notifiable): MailMessage
    {
        $timezone = (string) config('app.timezone');

        return $this->mailFromTemplate(MailTemplate::PasswordChanged, [
            // Unset in a job queued before it existed.
            'change' => isset($this->at) ? [
                'at' => LocalizedDate::dateTime(Carbon::createFromTimestamp($this->at, $timezone))." ({$timezone})",
                'device' => $this->device ?? __('Unknown device'),
            ] : null,
            'reset_url' => route('password.request'),
        ]);
    }
}
