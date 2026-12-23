<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use App\Features\Member\MemberConfigCategory;
use App\Mail\Template\MailTemplate;
use App\Models\KnownBrowser;
use App\Models\Member;
use App\Notifications\Concerns\HoldsAddress;
use App\Notifications\Concerns\RendersMailTemplate;
use App\Notifications\HeldAddress;
use App\Support\LocalizedDate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;

class NewBrowserLoginNotification extends Notification implements HeldAddress, ShouldQueue
{
    use HoldsAddress;
    use Queueable;
    use RendersMailTemplate;

    /** So that whoever holds the password cannot fill the member's mailbox by signing in without the cookie. */
    public const A_DAY = 10;

    private const DAY = 86400;

    /**
     * @param  string|null  $device  null when the user agent names nothing known
     * @param  int|null  $browser  the row that makes the browser known, by its id
     */
    public function __construct(
        public readonly int $at,
        public readonly ?string $device,
        string $locale,
        public readonly ?int $browser = null,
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

    /** After the last try, in a worker or once the response is out: still untold, so owed at the next sign-in. */
    public function failed(): void
    {
        // Unset in a job queued before it existed.
        $row = isset($this->browser) ? KnownBrowser::find($this->browser) : null;
        if ($row === null) {
            return;
        }
        $row->delete();
        // It filled no mailbox.
        RateLimiter::decrement(self::limiter($row->member_id), self::DAY);
    }

    /** Counts one mail to the member; false once the day's are used up. */
    public static function spend(Member $member): bool
    {
        return RateLimiter::attempt(self::limiter((int) $member->getKey()), self::A_DAY, static fn (): bool => true, self::DAY);
    }

    private static function limiter(int $member): string
    {
        return "new-browser-notice|{$member}";
    }
}
