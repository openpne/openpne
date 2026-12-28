<?php

declare(strict_types=1);

namespace App\Notifications\Member;

use App\Auth\Reauth\ReauthGrants;
use App\Features\Member\ExternalAccounts;
use App\Features\Member\MemberConfigCategory;
use App\Mail\Template\MailTemplate;
use App\Models\KnownBrowser;
use App\Models\Member;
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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

class NewBrowserLoginNotification extends Notification implements HeldAddress, ShouldQueue
{
    use HoldsAddress;
    use Queueable;
    use RendersMailTemplate;
    use TellsOnSiteWithoutMail {
        toArray as private told;
    }

    /** So that whoever holds the password cannot fill the member's mailbox by signing in without the cookie. */
    public const A_DAY = 10;

    private const DAY = 86400;

    /** Tells this mail from others when its count is given back. */
    private readonly string $mark;

    /**
     * @param  string|null  $device  null when the user agent names nothing known
     * @param  int|null  $browser  the row that makes the browser known, by its id
     * @param  string|null  $limiter  what spend() counted it on
     */
    public function __construct(
        public readonly int $at,
        public readonly ?string $device,
        string $locale,
        public readonly ?int $browser = null,
        public readonly ?string $limiter = null,
    ) {
        $this->mark = bin2hex(random_bytes(16));
        $this->locale($locale);
    }

    protected function securityEvent(): string
    {
        return 'new_login';
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $providers = self::inPlaceOfPassword($notifiable);

        return ($providers === null ? [] : ['reason' => 'new_login_external', 'name' => $providers]) + $this->told($notifiable);
    }

    /** The services a member without a password signs in with: a new password here does not shut out who holds an account there. */
    private static function inPlaceOfPassword(object $notifiable): ?string
    {
        $providers = $notifiable instanceof Member && blank($notifiable->getAuthPassword()) ? array_column(ExternalAccounts::usable($notifiable), 'name') : [];

        return $providers === [] ? null : implode(', ', $providers);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $timezone = (string) config('app.timezone');

        return $this->mailFromTemplate(MailTemplate::NewBrowserLogin, [
            'login' => [
                'at' => LocalizedDate::dateTime(Carbon::createFromTimestamp($this->at, $timezone))." ({$timezone})",
                'device' => $this->device ?? __('Unknown device'),
            ],
            'provider' => self::inPlaceOfPassword($notifiable),
            'password_url' => MemberConfigCategory::passwordUrl(),
            'reset_url' => route('password.request'),
            'config_url' => route('member.config'),
        ]);
    }

    /** After the last try, in a worker or once the response is out: still untold, so owed at the next sign-in. */
    public function failed(): void
    {
        // Both unset in a job queued before they existed.
        if (isset($this->browser)) {
            KnownBrowser::whereKey($this->browser)->delete();
        }
        // It filled no mailbox. Once, though a job may fail again when retried, or fail here and at its sender.
        if (isset($this->limiter, $this->mark) && Cache::add("new-browser-refund|{$this->mark}", true, self::DAY)) {
            RateLimiter::decrement($this->limiter, self::DAY);
        }
    }

    /** Counts one mail to the member; false once the day's are used up. */
    public static function spend(string $limiter): bool
    {
        return RateLimiter::attempt($limiter, self::A_DAY, static fn (): bool => true, self::DAY);
    }

    /** Anew with each password, as a sign-in with the new one is news whatever came with the old. */
    public static function limiter(Member $member): string
    {
        return "new-browser-notice|{$member->getKey()}|".ReauthGrants::digest('new-browser-notice', (string) $member->password);
    }
}
