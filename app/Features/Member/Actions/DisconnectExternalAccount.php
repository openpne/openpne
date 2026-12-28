<?php

declare(strict_types=1);

namespace App\Features\Member\Actions;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthTargetGone;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Auth\WaysIn;
use App\Models\ExternalAccount;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/** Whoever signed in with the account is signed out with it, on every device but the one in use. */
final class DisconnectExternalAccount
{
    use SyncsCallerInstance, VerifiesReauthProof;

    public function __invoke(Member $viewer, int $id, ReauthProof $proof, Session $keep): ExternalAccount
    {
        [$account, $fresh] = DB::transaction(function () use ($viewer, $id, $proof, $keep): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($keep, $fresh)) {
                throw new AuthenticationException;
            }
            // Before the proof, so that one for an account already gone spends nothing.
            $account = ExternalAccount::whereKey($id)->where('member_id', $fresh->getKey())->lockForUpdate()->first() ?? throw new ReauthTargetGone;
            WaysIn::keep(WaysIn::isLastAccount($fresh, $account));
            $this->verifyReauthProof($fresh, $proof, $keep);
            $account->delete();
            SessionRevocation::revokeMember($fresh, $keep);

            return [$account, $fresh];
        }, attempts: 3);
        $this->syncCaller($viewer, $fresh);

        return $account;
    }
}
