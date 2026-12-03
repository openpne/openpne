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
        // Hashed before the transaction, which holds SQLite's write lock from its first statement.
        $hash = Hash::make($password);

        $fresh = DB::transaction(function () use ($member, $hash, $purgeSessions): Member {
            // A stolen-password attacker could have requested an email change, and it goes before the
            // member's row is locked, the order ConfirmEmailChange takes the two in.
            EmailChangeRequest::where('member_id', $member->getKey())->delete();

            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $locked->forceFill(['password' => $hash])->save();

            if ($purgeSessions) {
                SessionRevocation::revokeMember($locked);
            }

            // A token minted for an owned AI account carries the old password's authority, as does
            // every OAuth connection signed in with that password.
            AiAccountTokens::revokeOwnedBy($locked);
            MemberTokens::deleteOAuth($locked);

            return $locked;
        });

        $this->syncCaller($member, $fresh);
    }
}
