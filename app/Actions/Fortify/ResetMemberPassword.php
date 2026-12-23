<?php

namespace App\Actions\Fortify;

use App\Auth\KnownBrowsers;
use App\Auth\PasswordResetLink;
use App\Auth\PasswordResetLinkUnusable;
use App\Features\Member\Actions\ChangeMemberPassword;
use App\Models\Member;
use App\Notifications\Member\PasswordChangedNotification;
use App\Support\SiteLocale;
use App\Support\UserAgentLabel;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetMemberPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    public function __construct(private readonly ChangeMemberPassword $change) {}

    /**
     * Validate and reset the member's forgotten password. The link is spent with the write; the
     * broker still deletes by address after this returns.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function reset(Member $member, array $input): void
    {
        // Supply the member's name (email is already in $input) so the context-word rule can reject a
        // password that embeds either.
        Validator::make(['name' => $member->name] + $input, [
            'password' => $this->passwordRules(),
        ])->validate();

        try {
            // A reset answers a possible compromise, so every session is revoked with none kept.
            ($this->change)($member, $input['password'], PasswordResetLink::read($member, (string) ($input['token'] ?? '')));
        } catch (PasswordResetLinkUnusable) {
            throw ValidationException::withMessages(['email' => __(Password::INVALID_TOKEN)]);
        }

        // Security alert to the member's own address (takeover detection), the same as an in-session
        // change. The password is changed and the link spent by now, so a failed enqueue is reported
        // rather than shown as a failed reset.
        rescue(function () use ($member): void {
            $member->notify((new PasswordChangedNotification(
                $member->locale ?? SiteLocale::default(), now()->getTimestamp(), UserAgentLabel::for(request()->userAgent()),
                [(int) $member->getKey(), (int) $member->session_generation],
            ))->sentTo($member->email));
            KnownBrowsers::expectAfterReset(app('session.store'), $member);
        });
    }
}
