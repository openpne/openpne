<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use App\Features\Member\MemberConfigCategory;
use App\Mail\Template\MailTemplate;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Support\LocalizedDate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class NewBrowserLoginNotification extends Notification implements ShouldQueue
{
    use Queueable;
    use RendersMailTemplate;

    /** @param  string|null  $device  null when the user agent names nothing known */
    public function __construct(
        public readonly int $at,
        public readonly ?string $device,
        string $locale,
    ) {
        $this->locale($locale);
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $timezone = (string) config('app.timezone');

        return $this->mailFromTemplate(MailTemplate::NewBrowserLogin, [
            'login' => [
                'at' => LocalizedDate::dateTime(Carbon::createFromTimestamp($this->at, $timezone))." ({$timezone})",
                'device' => $this->device ?? __('Unknown device'),
            ],
            'password_url' => MemberConfigCategory::passwordUrl(),
            'reset_url' => route('password.request'),
            'config_url' => route('member.config'),
        ]);
    }
}
