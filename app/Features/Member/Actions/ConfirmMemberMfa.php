<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\MfaSetupBinding;
use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Features\Member\MfaAlreadyConfirmed;
use App\Features\Member\MfaSetupCodeRejected;
use App\Features\Member\SecondFactorUndoLink;
use App\Features\Member\UndoableRegistrations;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Fortify;

class ConfirmMemberMfa
{
    use MintsRecoveryCodes, SyncsCallerInstance;

    public function __construct(private readonly ConfirmTwoFactorAuthentication $confirm) {}

    /**
     * Returns the fingerprint of the recovery codes minted when this is the member's first second
     * factor, and the link that takes the set-up back.
     *
     * @return array{string|null, SecondFactorUndoLink}
     *
     * @throws ReauthGrantRefused
     * @throws MfaAlreadyConfirmed
     * @throws MfaSetupCodeRejected
     */
    public function __invoke(Member $viewer, string $code, Session $keep, ?string $grantId): array
    {
        [$fresh, $fingerprint, $undo] = DB::transaction(function () use ($viewer, $code, $keep, $grantId): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($keep, $fresh)) {
                throw new AuthenticationException;
            }
            if ($fresh->hasEnabledTwoFactorAuthentication()) {
                throw new MfaAlreadyConfirmed;
            }
            abort_if(blank($fresh->two_factor_secret), 403);

            // Bound to the secret the check made, so a set-up started again since then cannot be confirmed with this grant.
            ReauthGrants::claim($keep, $fresh, ReauthPurpose::MfaSetup, Fortify::currentEncrypter()->decrypt($fresh->two_factor_secret), $grantId);

            $firstFactor = ! $fresh->passkeys()->exists();
            try {
                ($this->confirm)($fresh, $code);
            } catch (ValidationException) {
                // Thrown after the claim held, so the grant is live for this secret; the rollback leaves it unused.
                throw new MfaSetupCodeRejected(MfaSetupBinding::present($fresh));
            }
            $fingerprint = $firstFactor ? $this->mintRecoveryCodes($fresh) : null;
            $fresh->forceFill(['mfa_setup_version' => (int) $fresh->mfa_setup_version + 1])->save();
            SessionRevocation::revokeMember($fresh, $keep);

            return [$fresh, $fingerprint, UndoableRegistrations::record($fresh, null)];
        });

        $this->syncCaller($viewer, $fresh);

        return [$fingerprint, $undo];
    }
}
