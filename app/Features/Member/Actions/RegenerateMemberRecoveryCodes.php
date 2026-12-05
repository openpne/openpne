<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Auth\SessionCredential;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The second factor is re-confirmed against the locked row: a parallel removal would otherwise mint
 * codes for a factor that no longer exists. Nothing is revoked, since no factor changes
 * (docs/internals/security.md, "Member two-factor authentication").
 */
class RegenerateMemberRecoveryCodes
{
    use MintsRecoveryCodes, SyncsCallerInstance, VerifiesReauthProof;

    /** Returns the fingerprint of the codes it minted. */
    public function __invoke(Member $viewer, ReauthProof $proof, Session $session): string
    {
        [$fresh, $fingerprint] = DB::transaction(function () use ($viewer, $proof, $session): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($session, $fresh)) {
                throw new AuthenticationException;
            }

            abort_unless($fresh->holdsSecondFactor(), 403);

            // Without a TOTP factor the password path would prove one factor only.
            if (! $fresh->hasEnabledTwoFactorAuthentication() && ! $proof->viaPasskey) {
                throw ValidationException::withMessages(['current_password' => __('Please confirm it is you with a passkey.')]);
            }

            $this->verifyReauthProof($fresh, $proof, $session);

            $fingerprint = $this->mintRecoveryCodes($fresh);

            return [$fresh, $fingerprint];
        });

        $this->syncCaller($viewer, $fresh);

        return $fingerprint;
    }
}
