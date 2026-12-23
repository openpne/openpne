<?php

declare(strict_types=1);

namespace App\Listeners\Auth;

use App\Auth\KnownBrowsers;
use App\Auth\SecondStepNotice;
use App\Models\Member;
use App\Notifications\Member\NewBrowserLoginNotification;
use App\Support\SecurityLog;
use App\Support\SiteLocale;
use App\Support\UserAgentLabel;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Throwable;

/**
 * Tells a member of a sign-in from a browser they had not signed in from (docs/internals/security.md,
 * "Sign-in notices"). Nothing here stops the sign-in: a failure is reported, and the member is told
 * when it leaves unknown whether the browser was known.
 */
class RecordKnownBrowser
{
    /** So that whoever holds the password cannot fill the member's mailbox by signing in without the cookie. */
    public const MAILS_A_DAY = 10;

    public function handleLogin(Login $event): void
    {
        $member = $event->user;
        if ($event->guard !== 'member' || ! $member instanceof Member) {
            return;
        }

        $new = null;
        try {
            $new = KnownBrowsers::recordLogin(request(), app('session.store'), $member);
            if ($new === null) {
                return;
            }
        } catch (Throwable $e) {
            report($e);
        }

        // The sign-in that completes a registration is the member's own.
        if ($member->wasRecentlyCreated) {
            return;
        }

        SecurityLog::event('login.new_browser', ['guard' => 'member', 'member_id' => $member->getKey()]);

        if ($new?->mail === false) {
            return;
        }

        // Past the limit the browser stays unknown, as after a mail that failed: still owed.
        if (rescue(fn (): bool => RateLimiter::tooManyAttempts(self::limiter($member), self::MAILS_A_DAY), false)) {
            rescue(fn () => $new?->row->delete());

            return;
        }

        $first = rescue(fn () => KnownBrowsers::unmailed($member));

        $notice = (new NewBrowserLoginNotification(
            now()->getTimestamp(), UserAgentLabel::for(request()->userAgent()), $member->locale ?? SiteLocale::default(),
            $new?->row->id, $first === null ? null : ['id' => $first->id, 'at' => (int) $first->unmailed_at, 'device' => $first->unmailed_device],
        ))->sentTo($member->email);
        // Before the mail is handed over, since one that fails puts it back.
        rescue(fn () => $first?->update(['unmailed_at' => null, 'unmailed_device' => null]));

        try {
            $member->notify($notice);
        } catch (Throwable $e) {
            report($e);
            rescue(fn () => $notice->failed());

            return;
        }

        rescue(fn () => RateLimiter::hit(self::limiter($member), 86400));
    }

    public function handleAuthenticated(Authenticated $event): void
    {
        $member = $event->user;
        if ($event->guard === 'member' && $member instanceof Member) {
            rescue(fn () => KnownBrowsers::keep(request(), app('session.store'), $member));
        }
    }

    public function handleTwoFactorFailed(TwoFactorAuthenticationFailed $event): void
    {
        if ($event->user instanceof Member) {
            SecondStepNotice::send(request(), $event->user);
        }
    }

    private static function limiter(Member $member): string
    {
        return 'new-browser-notice|'.$member->getKey();
    }
}
