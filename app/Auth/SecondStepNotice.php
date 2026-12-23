<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\Member;
use App\Notifications\Member\SecondStepFailedNotification;
use App\Support\SiteLocale;
use App\Support\UserAgentLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells a member that a browser they never signed in from gave their password and then failed the
 * second step (docs/internals/security.md, "Sign-in notices").
 */
final class SecondStepNotice
{
    private const INTERVAL_SECONDS = 86400;

    private const RETRY_SECONDS = 60;

    public static function send(Request $request, Member $member): void
    {
        $claim = 'second-step-notice|'.$member->getKey();

        try {
            // A record that cannot be read leaves the browser unknown.
            if (rescue(fn (): bool => KnownBrowsers::knows($request, $member), false) || ! Cache::add($claim, true, self::INTERVAL_SECONDS)) {
                return;
            }
        } catch (Throwable $e) {
            report($e);

            return;
        }

        try {
            $member->notify(new SecondStepFailedNotification(
                now()->getTimestamp(), UserAgentLabel::for($request->userAgent()), $member->locale ?? SiteLocale::default(),
            ));
        } catch (Throwable $e) {
            report($e);
            // Not at once, so a mail server that hangs does not hold every wrong code.
            Cache::put($claim, true, self::RETRY_SECONDS);
        }
    }
}
