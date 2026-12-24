<?php

namespace App\Features\Member\Actions;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Member\AdministratorLock;
use App\Models\Member;
use App\Notifications\Member\MfaDisabledNotification;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;

/**
 * The admin panel's removal of every second factor, with no proof asked of the member
 * (docs/internals/security.md, "Member two-factor authentication"). Refuses the actor's own factors, and, under
 * AdministratorLock, an actor whose role or generation changed after the request read it (docs/internals/administrators.md, "Locks").
 */
class DisableMemberMfaByAdministrator
{
    public function __construct(private readonly ForceDisableMemberMfa $forceDisable) {}

    /** @param  Member  $actor  the administrator acting from the admin panel */
    public function __invoke(Member $member, Member $actor): AdministratorMfaResult
    {
        if ((int) $member->getKey() === (int) $actor->getKey()) {
            return AdministratorMfaResult::OwnFactors;
        }

        $held = DB::transaction(function () use ($member, $actor): ?bool {
            $administrators = AdministratorLock::hold();
            // Locking, though hold() already holds the row: a plain read here would fix the snapshot before
            // the member is locked, and a passkey registered in between would read as no factor held.
            if (! $administrators->contains((int) $actor->getKey())
                || (int) Member::whereKey($actor->getKey())->lockForUpdate()->value('admin_generation') !== (int) $actor->admin_generation) {
                return null;
            }

            return ($this->forceDisable)($member);
        }, attempts: 3);

        if ($held === null) {
            return AdministratorMfaResult::ActorNotAdministrator;
        }
        if (! $held) {
            return AdministratorMfaResult::NothingHeld;
        }

        // Recorded before the enqueue, whose failure is reported: the factors are gone by now.
        app(RecordAdminOperation::class)(AdminOperationType::MemberMfaDisabled, $actor, (int) $member->getKey());
        rescue(fn () => SecurityLog::event('mfa.disabled', [
            'guard' => 'member',
            'member_id' => $member->getKey(),
            'via' => 'admin',
            'admin_member_id' => $actor->getKey(),
        ]));
        rescue(fn () => $member->notify(new MfaDisabledNotification($member->locale ?? app()->getLocale())));

        return AdministratorMfaResult::Disabled;
    }
}
