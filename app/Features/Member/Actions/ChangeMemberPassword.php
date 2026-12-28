<?php

namespace App\Features\Member\Actions;

use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Auth\Reauth\ExternalProof;
use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Features\AiAccount\AiAccountTokens;
use App\Features\AiAccount\MemberTokens;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

/**
 * The caller mails and logs once this returns. A member changing it while signed in passes the
 * session, the one not revoked, and the grant this claims; a reset passes the link this spends, and
 * every session is revoked.
 */
class ChangeMemberPassword
{
    use SyncsCallerInstance;

    /**
     * @throws ReauthGrantRefused
     * @throws PasswordResetLinkUnusable
     */
    public function __invoke(Member $member, string $password, Session|PasswordAuthority $authority, mixed $grant = null): void
    {
        // Hashed before the transaction, which takes SQLite's write lock at BEGIN.
        $hash = Hash::make($password);

        $keep = $authority instanceof Session ? $authority : null;

        $fresh = DB::transaction(function () use ($member, $hash, $authority, $keep, $grant): Member {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            if ($authority instanceof PasswordAuthority) {
                $authority->spend($locked);
            } else {
                if (! SessionCredential::stillHolds($authority, $locked)) {
                    throw new AuthenticationException;
                }
                // Claimed on the old hash, which the grant's factors were taken from.
                ReauthGrants::claim($authority, $locked, ReauthPurpose::PasswordChange, null, $grant);
            }
            // A first one is set by who has just signed in with the account, which stays then.
            $account = $authority instanceof Session && blank($locked->getAuthPassword()) ? ExternalProof::lastAccount($authority) : null;
            $locked->forceFill(['password' => $hash])->save();
            PasswordHelpers::settle($locked, $authority, keepAccount: $account);
            // A link asked for before the change would set yet another password.
            Password::broker(config('fortify.passwords'))->deleteToken($locked);

            SessionRevocation::revokeMember($locked, $keep);

            // A token minted for an owned AI account carries the old password's authority, as does
            // every OAuth connection signed in with that password.
            AiAccountTokens::revokeOwnedBy($locked);
            MemberTokens::deleteOAuth($locked);

            return $locked;
        }, attempts: 3);

        $this->syncCaller($member, $fresh);
    }
}
