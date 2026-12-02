<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Models\Member;
use App\Models\MfaResetRequest;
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
    public function __invoke(Member $viewer, ReauthProof $proof): string
    {
        [$fresh, $fingerprint] = DB::transaction(function () use ($viewer, $proof): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();

            abort_unless($fresh->holdsSecondFactor(), 403);

            // Without a TOTP factor the password path would prove one factor only.
            if (! $fresh->hasEnabledTwoFactorAuthentication() && ! $proof->viaPasskey) {
                throw ValidationException::withMessages(['current_password' => __('Please confirm it is you with a passkey.')]);
            }

            $this->verifyReauthProof($fresh, $proof);

            $fingerprint = $this->mintRecoveryCodes($fresh);

            // Regenerating proves a second factor is held, so a lost-factor reset link is moot.
            MfaResetRequest::where('member_id', $fresh->getKey())->delete();

            return [$fresh, $fingerprint];
        });

        $this->syncCaller($viewer, $fresh);

        return $fingerprint;
    }
}
