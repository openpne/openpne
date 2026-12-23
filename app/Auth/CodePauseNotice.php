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
 * the refusal as it is and is tried again at a later refused code, at most one a minute: the claim keeps
 * codes refused together from each sending it, and a mail server that hangs from holding every one of them.
 */
final class CodePauseNotice
{
    private const RETRY_SECONDS = 60;

    /** @param bool $begins whether this refusal is the one the pause begins with */
    public static function send(string $counter, bool $begins, Member $member, Notification $notice): void
    {
        $owed = $counter.':notice-owed';

        if (! $begins && (! Cache::has($owed) || ! Cache::add($counter.':notice-retry', true, self::RETRY_SECONDS))) {
            return;
        }

        // Also as a pause begins, so one an earlier pause left does not send a second notice for this one.
        Cache::forget($owed);

        try {
            $member->notify($notice);
        } catch (Throwable $e) {
            report($e);
            Cache::put($owed, true, ReauthCodeBudget::PAUSE_SECONDS);
        }
    }
}
