<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Returns whether a live (confirmed) factor was removed; only that is a credential change to revoke
 * sessions and alert over. The proof is verified inside the lock the factor is removed under.
 */
class DisableMemberMfa
{
    use SyncsCallerInstance, VerifiesReauthProof;

    public function __construct(private readonly DisableTwoFactorAuthentication $disable) {}

    /** @param  string|null  $version  the `mfa_setup_version` a pending cancel drew, which must still be current */
    public function __invoke(Member $viewer, ReauthProof $proof, Session $keep, ?string $version = null): bool
    {
        [$fresh, $wasEnabled] = DB::transaction(function () use ($viewer, $proof, $keep, $version): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($keep, $fresh)) {
                throw new AuthenticationException;
            }

            // Nothing to disable — don't revoke sessions over a no-op (stale tab double-submit).
            if (blank($fresh->two_factor_secret)) {
                return [$fresh, false];
            }

            $wasEnabled = $fresh->hasEnabledTwoFactorAuthentication();

            // A request validated as a pending cancel carries no proof, so a factor that went live
            // under it fails closed here.
            if ($wasEnabled) {
                $this->verifyReauthProof($fresh, $proof, $keep);
            } elseif ($version !== (string) (int) $fresh->mfa_setup_version) {
                return [$fresh, false];
            }

            $codes = $fresh->getAttribute('two_factor_recovery_codes');
            ($this->disable)($fresh);
            $fresh->forceFill(['mfa_setup_version' => (int) $fresh->mfa_setup_version + 1])->save();
            if ($wasEnabled) {
                SessionRevocation::revokeMember($fresh, $keep);
            } else {
                // Fortify clears the codes too, which an inert set-up never owned.
                $fresh->forceFill(['two_factor_recovery_codes' => $codes])->save();
            }

            return [$fresh, $wasEnabled];
        });

        $this->syncCaller($viewer, $fresh);

        return $wasEnabled;
    }
}
