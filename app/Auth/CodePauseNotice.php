<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\Reauth\ReauthCodeBudget;
use App\Models\Member;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Tells a member that their authenticator codes are paused. A mail that cannot be handed over leaves
 * the refusal as it is and is tried again at the next refused code.
 */
final class CodePauseNotice
{
    /** @param bool $begins whether this refusal is the one the pause begins with */
    public static function send(string $counter, bool $begins, Member $member, Notification $notice): void
    {
        $owed = $counter.':notice-owed';
        // Taken either way, so one an earlier pause left does not send a second notice for this one.
        $wasOwed = Cache::pull($owed) !== null;

        if (! $begins && ! $wasOwed) {
            return;
        }

        try {
            $member->notify($notice);
        } catch (Throwable $e) {
            report($e);
            Cache::put($owed, true, ReauthCodeBudget::PAUSE_SECONDS);
        }
    }
}
