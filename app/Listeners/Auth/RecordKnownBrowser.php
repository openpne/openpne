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
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Throwable;

/**
 * Tells a member of a sign-in from a browser they had not signed in from (docs/internals/security.md,
 * "Sign-in notices"). Nothing here stops the sign-in: a failure is reported, and the member is told
 * when it leaves unknown whether the browser was known.
 */
class RecordKnownBrowser
{
    public function handleLogin(Login $event): void
    {
        $member = $event->user;
        if ($event->guard !== 'member' || ! $member instanceof Member) {
            return;
        }

        $browser = null;
        try {
            $browser = KnownBrowsers::recordLogin(request(), app('session.store'), $member);
            if ($browser === null) {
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

        $limiter = NewBrowserLoginNotification::limiter($member);
        // Past the limit the browser stays unknown, as after a mail that failed: still owed.
        if (rescue(fn (): bool => NewBrowserLoginNotification::spend($limiter), true) === false) {
            rescue(fn () => $browser?->delete());

            return;
        }

        try {
            $member->notify((new NewBrowserLoginNotification(
                now()->getTimestamp(), UserAgentLabel::for(request()->userAgent()), $member->locale ?? SiteLocale::default(), $browser?->id, $limiter,
            ))->sentTo($member->email));
        } catch (Throwable $e) {
            report($e);
            // Untold, so the next sign-in from it is a first one again.
            rescue(fn () => $browser?->delete());
        }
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
}
