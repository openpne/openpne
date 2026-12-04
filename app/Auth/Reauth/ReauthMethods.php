<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Models\Member;

/** The ways a member can pass an identity check that issues a grant, as both surfaces offer them. */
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
     * Strongest first, for a device that can use passkeys; resources/js/lib/reauth-methods.ts must agree.
     *
     * @param  array{password: bool, totp: bool, totpPaused: bool, passkey: bool, recoveryCodes: bool}  $state
     * @return list<'passkey'|'totp'|'recovery'|'password'>
     */
    public static function usable(array $state): array
    {
        $secondFactor = $state['totp'] || $state['passkey'];

        return array_values(array_filter([
            $state['passkey'] ? 'passkey' : null,
            $state['password'] && $state['totp'] && ! $state['totpPaused'] ? 'totp' : null,
            $state['password'] && $secondFactor && $state['recoveryCodes'] ? 'recovery' : null,
            $state['password'] && ! $secondFactor ? 'password' : null,
        ]));
    }
}
