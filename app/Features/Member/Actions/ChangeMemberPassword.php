<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Features\AiAccount\AiAccountTokens;
use App\Features\AiAccount\MemberTokens;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * The caller mails and logs once this returns. A member changing it while signed in passes `$keep`,
 * the one session not revoked, and the grant this claims; without `$keep` the caller has verified
 * the right itself, as a reset link does.
 */
class ChangeMemberPassword
{
    use SyncsCallerInstance;

    /** @throws ReauthGrantRefused */
    public function __invoke(Member $member, string $password, ?Session $keep, mixed $grant = null): void
    {
        // Hashed before the transaction, which takes SQLite's write lock at BEGIN.
        $hash = Hash::make($password);

        $fresh = DB::transaction(function () use ($member, $hash, $keep, $grant): Member {
            // The member's row before the pending email change, the order an email-change request and confirmation take them in.
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            if ($keep !== null) {
                if (! SessionCredential::stillHolds($keep, $locked)) {
                    throw new AuthenticationException;
                }
                // Claimed on the old hash, which the grant's factors were taken from.
                ReauthGrants::claim($keep, $locked, ReauthPurpose::PasswordChange, null, $grant);
            }
            $locked->forceFill(['password' => $hash])->save();

            SessionRevocation::revokeMember($locked, $keep);

            // A token minted for an owned AI account carries the old password's authority, as does
            // every OAuth connection signed in with that password.
            AiAccountTokens::revokeOwnedBy($locked);
            MemberTokens::deleteOAuth($locked);

            // A stolen-password attacker could have requested an email change.
            EmailChangeRequest::where('member_id', $locked->getKey())->delete();

            return $locked;
        });

        $this->syncCaller($member, $fresh);
    }
}
