<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Auth\WaysIn;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\DeletePasskey;

/**
 * Returns the removed passkey, or null when the member no longer holds that id — a concurrent double
 * delete must revoke, log and mail once. The proof is verified only once the passkey is found, so a
 * check for one already gone compares no code and spends no proof.
 */
class DeleteMemberPasskey
{
    use SyncsCallerInstance, VerifiesReauthProof;

    public function __construct(private readonly DeletePasskey $delete) {}

    public function __invoke(Member $viewer, int $passkeyId, ReauthProof $proof, Session $keep): ?Passkey
    {
        [$passkey, $fresh] = DB::transaction(function () use ($viewer, $passkeyId, $proof, $keep): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($keep, $fresh)) {
                throw new AuthenticationException;
            }

            $passkey = $fresh->passkeys()->whereKey($passkeyId)->lockForUpdate()->first();
            if ($passkey === null) {
                return [null, $fresh];
            }

            WaysIn::keep(WaysIn::isLastPasskey($fresh, $passkeyId));
            $this->verifyReauthProof($fresh, $proof, $keep);

            ($this->delete)($fresh, $passkey);

            // The codes stand in for a second factor, so they go with the last one
            // (docs/internals/security.md, "Member two-factor authentication").
            if (! $fresh->holdsSecondFactor()) {
                $fresh->forceFill(['two_factor_recovery_codes' => null])->save();
            }

            SessionRevocation::revokeMember($fresh, $keep);

            return [$passkey, $fresh];
        });

        $this->syncCaller($viewer, $fresh);

        return $passkey;
    }
}
