<?php

namespace App\Features\Member\Actions;

use App\Auth\SessionCredential;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Notifications\Member\EmailChangeConfirmationNotification;
use App\Notifications\Member\EmailChangeNoticeNotification;
use App\Rules\NewEmailAddress;
use App\Support\SecurityLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The confirmation goes to the proposed address and the notice to the current one; `members.email` is
 * not touched until confirmation. Both pin their address as an on-demand notifiable: the notifications
 * queue, and resolving a Member notifiable at send time could misroute the notice.
 */
class RequestEmailChange
{
    /** @throws AuthenticationException when the locked member is gone, login-rejected, or no longer the session's credential */
    public function __invoke(Member $member, string $newEmail, Session $session): void
    {
        $newEmail = Str::lower(Str::trim($newEmail));
        if (! NewEmailAddress::accepts($newEmail)) {
            throw new InvalidArgumentException('An email change is only requested for an address NewEmailAddress accepts.');
        }

        // One row per member: `upsert` is atomic, so a re-request refreshes the token in place and two
        // concurrent requests cannot race the unique index.
        $raw = Str::random(40);
        $rawCancel = Str::random(40);
        $currentEmail = DB::transaction(function () use ($member, $newEmail, $session, $raw, $rawCancel): string {
            // Locked so a password change in flight commits first: the link outlives the session, so a change
            // committed since the reauth refuses it here.
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->is_login_rejected || ! $this->stillHolds($session, $locked)) {
                throw new AuthenticationException;
            }

            EmailChangeRequest::upsert(
                [[
                    'member_id' => $locked->getKey(),
                    'new_email' => $newEmail,
                    'token' => hash('sha256', $raw),
                    'cancel_token' => hash('sha256', $rawCancel),
                    'created_at' => now(),
                ]],
                ['member_id'],
                ['new_email', 'token', 'cancel_token', 'created_at'],
            );

            return (string) $locked->email;
        });

        // Logged before the fallible sends, and with the new address, which is the change's subject.
        SecurityLog::event('email.change_requested', [
            'guard' => 'member',
            'member_id' => $member->getKey(),
            'new_email' => $newEmail,
        ]);

        Notification::route('mail', $newEmail)->notify(
            new EmailChangeConfirmationNotification($raw, (int) $member->getKey(), app()->getLocale()),
        );

        Notification::route('mail', $currentEmail)->notify(
            new EmailChangeNoticeNotification($newEmail, $rawCancel, app()->getLocale()),
        );
    }

    /** A passwordless member signed in by passkey has no password hash in the session, and is refused once the row has a password. */
    private function stillHolds(Session $session, Member $locked): bool
    {
        if ($locked->password === null && ! $session->has('password_hash_'.Auth::getDefaultDriver())) {
            return true;
        }

        return SessionCredential::stillHolds($session, $locked);
    }
}
