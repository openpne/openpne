<?php

namespace App\Auth\Reauth;

use App\Auth\LoginCodeBudget;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use LogicException;

trait VerifiesReauthProof
{
    /**
     * `$locked` must be the member row read FOR UPDATE in the caller's transaction. Only reached after
     * the password rule passed at the request boundary, so a wrong password never marks a TOTP code
     * used nor spends a recovery code.
     */
    private function verifyReauthProof(Member $locked, ReauthProof $proof, Session $session): void
    {
        // Under the lock, so a logout that committed after the rules passed proves nothing.
        if (! ReauthLogin::holds($session, $locked)) {
            throw new ReauthLoginEnded;
        }

        // The request-boundary rule read the member as loaded when the request began; a password
        // changed since must not be proven by what was true then.
        if ($proof->offered && ! $proof->viaPasskey && ! $proof->viaExternal && ! Hash::check($proof->password, (string) $locked->password)) {
            throw ValidationException::withMessages(['current_password' => __('validation.current_password')]);
        }

        if ($proof->viaPasskey && ($proof->unspentPurpose === null || ! PasskeyProof::consume($session, $locked, $proof->unspentPurpose, $proof->subject))) {
            throw ValidationException::withMessages(['current_password' => __('Please confirm it is you again.')]);
        }

        if ($proof->viaExternal) {
            ExternalProof::demand($session, $locked, $proof->unspentPurpose ?? throw new LogicException('A proof names its purpose.'), $proof->subject);
        }

        // A request that was asked for nothing reaches here only because the state it was validated
        // against has since changed.
        if (! $proof->offered
            || ($proof->secondFactorDemanded !== null && $locked->holdsSecondFactor() !== $proof->secondFactorDemanded)
            || ($proof->totpLive !== null && $locked->hasEnabledTwoFactorAuthentication() !== $proof->totpLive)) {
            throw ValidationException::withMessages([
                'current_password' => __('Your two-factor settings changed while this page was open. Please try again.'),
            ]);
        }

        // A filled recovery code wins over a TOTP code, as the login challenge does.
        if ($proof->comparesCode()) {
            $this->verifyTotpCode($locked, (string) $proof->code);
        } elseif ($proof->secondFactorDemanded === true) {
            $this->spendRecoveryCode($locked, (string) $proof->recoveryCode);
        }

        if ($proof->viaExternal && $proof->unspentPurpose !== null) {
            ExternalProof::consume($session, $locked, $proof->unspentPurpose, $proof->subject);
        }

        // After the commit, so a rolled-back proof keeps the id.
        DB::afterCommit(fn () => session()->migrate(true));
    }

    private function spendRecoveryCode(Member $locked, string $offered): void
    {
        $matched = collect($locked->recoveryCodes())->first(fn (string $code): bool => hash_equals($code, $offered));

        if ($matched === null) {
            throw ValidationException::withMessages([
                'recovery_code' => __('The provided two factor recovery code was invalid.'),
            ]);
        }

        $locked->replaceRecoveryCode($matched);
    }

    private function verifyTotpCode(Member $locked, string $code): void
    {
        $provider = app(TwoFactorAuthenticationProvider::class);

        if (! $provider->verify(Fortify::currentEncrypter()->decrypt($locked->two_factor_secret), $code)) {
            throw ValidationException::withMessages([
                'code' => __('The authenticator app code is incorrect.'),
            ]);
        }

        // After the commit, so an Action that verifies inside its own transaction keeps the count when it rolls back.
        // The sign-in count goes with it: the member has just shown the app is theirs.
        DB::afterCommit(function () use ($locked): void {
            app(ReauthCodeBudget::class)->clear($locked);
            app(LoginCodeBudget::class)->clear($locked);
        });
    }
}
