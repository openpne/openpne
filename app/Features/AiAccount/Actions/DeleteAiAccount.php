<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Actions;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthTargetGone;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Auth\SessionCredential;
use App\Features\AiAccount\MemberTokens;
use App\Features\Member\Actions\AdministratorRoleHeld;
use App\Features\Member\Actions\SyncsCallerInstance;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * Deletion is member withdrawal rather than a second delete path, and is deliberately not gated on
 * the site setting: switching AI accounts off must not trap the ones already out there. The proof is
 * verified and the withdrawal started in one commit before the irreversible purge
 * (docs/internals/security.md, "Member re-authentication").
 */
class DeleteAiAccount
{
    use SyncsCallerInstance, VerifiesReauthProof;

    public function __construct(private readonly WithdrawMember $withdrawMember) {}

    /** @throws ReauthTargetGone when the account is gone, not the owner's, or already being withdrawn */
    public function __invoke(Member $owner, Member $aiAccount, ReauthProof $proof, Session $keep): void
    {
        $aiAccountId = (int) $aiAccount->getKey();

        // Owner before account as ActorLock locks, and no retry: a second run would verify again, which the provider refuses for a TOTP code it already accepted.
        [$lockedOwner, $locked] = DB::transaction(function () use ($owner, $aiAccountId, $proof, $keep): array {
            $lockedOwner = Member::whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($keep, $lockedOwner)) {
                throw new AuthenticationException;
            }

            $locked = Member::whereKey($aiAccountId)->lockForUpdate()->first();
            if ($locked === null || ! $locked->isAiAccount() || (int) $locked->owner_member_id !== (int) $lockedOwner->getKey()
                || $locked->withdrawal_started_at !== null) {
                throw new ReauthTargetGone;
            }
            if ($locked->isAdministrator()) {
                throw new AdministratorRoleHeld;
            }

            $this->verifyReauthProof($lockedOwner, $proof, $keep);

            $locked->forceFill(['withdrawal_started_at' => now()])->save();
            MemberTokens::deleteAll($locked);

            return [$lockedOwner, $locked];
        });

        $this->syncCaller($owner, $lockedOwner);

        $this->withdrawMember->purge($locked);

        // Beside the `member.withdrawn` the withdrawal logs: that one records the row going away,
        // this one whose account it was.
        SecurityLog::event('ai_account.deleted', [
            'member_id' => $aiAccountId,
            'owner_id' => $owner->getKey(),
        ]);
    }
}
