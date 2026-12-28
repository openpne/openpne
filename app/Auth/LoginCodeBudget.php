<?php

declare(strict_types=1);

namespace App\Auth;

use App\Auth\Reauth\ReauthCodeBudget;
use App\Features\Auth\SecondLoginStep;
use App\Models\Member;
use App\Notifications\Member\MfaLoginCodesPausedNotification;
use App\Support\AtomicCounter;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/** See docs/internals/security.md, "The sign-in code budget". */
class LoginCodeBudget
{
    /**
     * Call before the code is compared and outside any transaction, as ReauthCodeBudget::reserve().
     */
    public function reserve(Member $member): void
    {
        $key = self::key($member);
        $failures = AtomicCounter::hit($key, ReauthCodeBudget::PAUSE_SECONDS);

        if ($failures <= ReauthCodeBudget::MAX_CONSECUTIVE) {
            return;
        }

        $begins = $failures === ReauthCodeBudget::MAX_CONSECUTIVE + 1;
        if ($begins) {
            SecurityLog::event('mfa.login_codes_paused', ['guard' => 'member', 'member_id' => $member->getKey()]);
        }
        CodePauseNotice::send($key, $begins, $member, new MfaLoginCodesPausedNotification($member->locale ?? app()->getLocale(), SecondLoginStep::via(request())));

        throw ValidationException::withMessages([
            'code' => __('Authenticator app codes are paused for signing in to your account after too many wrong ones. Use a recovery code or a passkey, or try again tomorrow.'),
        ])->redirectTo(route('two-factor.login'));
    }

    public function clear(Member $member): void
    {
        Cache::forget(self::key($member));
    }

    /** Named by the secret too, so a member who sets the app up again starts afresh. */
    private static function key(Member $member): string
    {
        return 'login-code-failures|'.$member->getKey().'|'.hash('sha256', (string) $member->two_factor_secret);
    }
}
