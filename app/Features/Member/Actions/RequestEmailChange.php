<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Notifications\Member\AccountSecurityNotification;
use App\Notifications\Member\EmailChangeConfirmationNotification;
use App\Notifications\Member\EmailChangeNoticeNotification;
use App\Rules\NewEmailAddress;
use App\Support\SecurityLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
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
    /**
     * @throws AuthenticationException when the locked member is gone or the session no longer holds it
     * @throws ReauthGrantRefused when the grant is not usable, with nothing written
     */
    public function __invoke(Member $member, string $newEmail, Session $session, ?string $grant): void
    {
        $newEmail = self::normalize($newEmail);
        if (! NewEmailAddress::accepts($newEmail)) {
            throw new InvalidArgumentException('An email change is only requested for an address NewEmailAddress accepts.');
        }

        // One row per member: `upsert` is atomic, so a re-request refreshes the token in place and two
        // concurrent requests cannot race the unique index.
        $raw = Str::random(40);
        $rawCancel = Str::random(40);
        $currentEmail = DB::transaction(function () use ($member, $newEmail, $session, $grant, $raw, $rawCancel): string {
            // Locked so a revocation in flight commits first: the link outlives the session, so a revocation
            // committed since the reauth refuses it here, and the row records the generation read here.
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();
            if ($locked === null || ! SessionCredential::stillHolds($session, $locked)) {
                throw new AuthenticationException;
            }

            ReauthGrants::claim($session, $locked, ReauthPurpose::EmailChange, null, $grant);

            EmailChangeRequest::upsert(
                [[
                    'member_id' => $locked->getKey(),
                    'member_session_generation' => (int) $locked->session_generation,
                    'new_email' => $newEmail,
                    'token' => hash('sha256', $raw),
                    'cancel_token' => hash('sha256', $rawCancel),
                    'created_at' => now(),
                ]],
                ['member_id'],
                ['member_session_generation', 'new_email', 'token', 'cancel_token', 'created_at'],
            );

            return (string) $locked->email;
        }, attempts: 3); // two members' requests can deadlock on the gaps of the unique indexes (MySQL)

        // Logged before the fallible sends, and with the new address, which is the change's subject.
        SecurityLog::event('email.change_requested', [
            'guard' => 'member',
            'member_id' => $member->getKey(),
            'new_email' => $newEmail,
        ]);

        Notification::route('mail', $newEmail)->notify(
            new EmailChangeConfirmationNotification($raw, (int) $member->getKey(), app()->getLocale()),
        );

        if ($currentEmail === '') {
            rescue(fn () => $member->notify(new AccountSecurityNotification('address_asked')));

            return;
        }
        Notification::route('mail', $currentEmail)->notify(
            new EmailChangeNoticeNotification($newEmail, $rawCancel, app()->getLocale()),
        );
    }

    public function pendingTo(Member $member, string $newEmail): bool
    {
        $pending = EmailChangeRequest::where('member_id', $member->getKey())->where('new_email', self::normalize($newEmail))->first();
        $fresh = $member->fresh();

        return $pending !== null && $fresh !== null && $pending->isLiveFor($fresh);
    }

    private static function normalize(string $newEmail): string
    {
        return Str::lower(Str::trim($newEmail));
    }
}
