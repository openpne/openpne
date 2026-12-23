<?php

declare(strict_types=1);

namespace App\Features\Member\Actions;

use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/** Ends every sign-in of the member but the one `$keep` holds, on any session driver. */
class LogOutOtherDevices
{
    use SyncsCallerInstance;

    /** @throws AuthenticationException */
    public function __invoke(Member $member, Session $keep): void
    {
        $fresh = DB::transaction(function () use ($member, $keep): Member {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($keep, $locked)) {
                throw new AuthenticationException;
            }

            SessionRevocation::revokeMember($locked, $keep);

            return $locked;
        });

        $this->syncCaller($member, $fresh);
    }
}
