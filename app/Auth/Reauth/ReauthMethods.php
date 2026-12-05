<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Models\Member;

/** The ways a member can pass an identity check, as both surfaces offer them. */
final class ReauthMethods
{
    /** @return array{password: bool, totp: bool, totpPaused: bool, passkey: bool, recoveryCodes: bool} */
    public static function of(Member $member): array
    {
        $totp = $member->hasEnabledTwoFactorAuthentication();

        return [
            'password' => filled($member->getAuthPassword()),
            'totp' => $totp,
            'totpPaused' => $totp && app(ReauthCodeBudget::class)->paused($member),
            'passkey' => $member->passkeys()->exists(),
            'recoveryCodes' => $member->recoveryCodes() !== [],
        ];
    }

    /**
     * Strongest first, for a device that can use passkeys. New recovery codes take two factors, so a
     * TOTP member's passkey comes with an authenticator code and no recovery code proves anything.
     *
     * @param  array{password: bool, totp: bool, totpPaused: bool, passkey: bool, recoveryCodes: bool}  $state
     * @return list<'passkey'|'totp'|'recovery'|'password'>
     */
    public static function usable(array $state, ?ReauthPurpose $purpose = null): array
    {
        if ($purpose === ReauthPurpose::MfaRecoveryCodes) {
            return $state['totp'] ? ($state['totpPaused'] ? [] : array_values(array_filter([
                $state['passkey'] ? 'passkey' : null,
                $state['password'] ? 'totp' : null,
            ]))) : ($state['passkey'] ? ['passkey'] : []);
        }

        $secondFactor = $state['totp'] || $state['passkey'];

        return array_values(array_filter([
            $state['passkey'] ? 'passkey' : null,
            $state['password'] && $state['totp'] && ! $state['totpPaused'] ? 'totp' : null,
            $state['password'] && $secondFactor && $state['recoveryCodes'] ? 'recovery' : null,
            $state['password'] && ! $secondFactor ? 'password' : null,
        ]));
    }

    /**
     * Why a page offers no method at all, when the paused codes are what took the last one away.
     *
     * @param  array{password: bool, totp: bool, totpPaused: bool, passkey: bool, recoveryCodes: bool}  $state
     */
    public static function pausedNote(array $state, ReauthPurpose $purpose): ?string
    {
        if (! $state['totpPaused'] || self::usable($state, $purpose) !== []) {
            return null;
        }

        return $purpose === ReauthPurpose::MfaRecoveryCodes
            ? __('New recovery codes need an authenticator app code, which is paused after too many wrong ones. Try again tomorrow.')
            : __('Authenticator app codes are paused after too many wrong ones, and no recovery codes are left.');
    }
}
