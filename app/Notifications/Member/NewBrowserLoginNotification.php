<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use App\Features\Member\MemberConfigCategory;
use App\Mail\Template\MailTemplate;
use App\Models\KnownBrowser;
use App\Notifications\Concerns\HoldsAddress;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\HeldAddress;
use App\Support\LocalizedDate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

class NewBrowserLoginNotification extends Notification implements HeldAddress, ShouldQueue
{
    use HoldsAddress;
    use Queueable;
    use RendersMailTemplate;

    /**
     * @param  string|null  $device  null when the user agent names nothing known
     * @param  int|null  $browser  the row that makes the browser known, by its id
     * @param  array{id: int, at: int, device: string|null}|null  $first  the row of an earlier sign-in no mail has told of; this mail is likely about the reader's own, and that one may not be
     */
    public function __construct(
        public readonly int $at,
        public readonly ?string $device,
        string $locale,
        public readonly ?int $browser = null,
        public readonly ?array $first = null,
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
        return $this->mailFromTemplate(MailTemplate::NewBrowserLogin, [
            'login' => $this->login($this->at, $this->device),
            // Unset, not null, in a job queued before this existed.
            'first' => isset($this->first) ? $this->login($this->first['at'], $this->first['device']) : null,
            'password_url' => MemberConfigCategory::passwordUrl(),
            'reset_url' => route('password.request'),
            'config_url' => route('member.config'),
        ]);
    }

    /** After the last try, in a worker or once the response is out: still untold, so owed at the next sign-in. */
    public function failed(): void
    {
        if (isset($this->browser)) {
            KnownBrowser::whereKey($this->browser)->delete();
        }
        if (isset($this->first)) {
            KnownBrowser::whereKey($this->first['id'])->update(['unmailed_at' => $this->first['at'], 'unmailed_device' => $this->first['device']]);
        }
    }

    /** @return array{at: string, device: string} */
    private function login(int $at, ?string $device): array
    {
        $timezone = (string) config('app.timezone');

        return [
            'at' => LocalizedDate::dateTime(Carbon::createFromTimestamp($at, $timezone))." ({$timezone})",
            'device' => $device ?? __('Unknown device'),
        ];
    }
}
