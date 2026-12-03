<?php

namespace App\Features\Member\Actions;

use App\Auth\SessionRevocation;
use App\Features\AiAccount\AiAccountTokens;
use App\Features\AiAccount\MemberTokens;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** The caller has verified the right to change the password, and mails and logs once this returns. */
class ChangeMemberPassword
{
    use SyncsCallerInstance;

    public function __invoke(Member $member, string $password, bool $purgeSessions): void
    {
        // Hashed before the transaction, which takes SQLite's write lock at BEGIN.
        $hash = Hash::make($password);

        // Retried whole: InnoDB can deadlock it against an email-change confirmation, which locks the
        // pending row before the member's.
        $fresh = DB::transaction(function () use ($member, $hash, $purgeSessions): Member {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $locked->forceFill(['password' => $hash])->save();

            if ($purgeSessions) {
                SessionRevocation::revokeMember($locked);
            }

            // A token minted for an owned AI account carries the old password's authority, as does
            // every OAuth connection signed in with that password.
            AiAccountTokens::revokeOwnedBy($locked);
            MemberTokens::deleteOAuth($locked);

            // A stolen-password attacker could have requested an email change.
            EmailChangeRequest::where('member_id', $locked->getKey())->delete();

            return $locked;
        }, 3);

        $this->syncCaller($member, $fresh);

        // Again once committed: on InnoDB a request re-authenticated with the old password waits out the
        // transaction on the member's row and lands before this.
        EmailChangeRequest::where('member_id', $member->getKey())->delete();
    }
}
