<?php

namespace App\Features\Member\Actions;

use App\Models\Member;
use App\Notifications\Member\MfaDisabledNotification;
use App\Support\SecurityLog;

/**
 * The admin panel's removal of every second factor, with no proof asked of the member
 * (docs/internals/security.md, "Member two-factor authentication"). The actor's own factors are refused
 * here as well as hidden in the panel.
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

        if (! ($this->forceDisable)($member)) {
            return AdministratorMfaResult::NothingHeld;
        }

        // Logged before the fallible enqueue, so a dead queue cannot hide the record.
        SecurityLog::event('mfa.disabled', [
            'guard' => 'member',
            'member_id' => $member->getKey(),
            'via' => 'admin',
            'admin_member_id' => $actor->getKey(),
        ]);
        $member->notify(new MfaDisabledNotification($member->locale ?? app()->getLocale()));

        return AdministratorMfaResult::Disabled;
    }
}
