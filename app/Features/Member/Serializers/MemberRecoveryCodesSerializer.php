<?php

namespace App\Features\Member\Serializers;

use App\Auth\Reauth\ReauthMethods;
use App\Features\Member\RecoveryCodesPage;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;

class MemberRecoveryCodesSerializer
{
    /** @return array{hasTotp: bool, hasPasskey: bool, count: int, arrivedFrom: 'passkey'|'mfa'|null, panelUrl: string|null, reauth: array<string, bool>} */
    public static function state(Member $member, Session $session): array
    {
        return [
            'hasTotp' => $member->hasEnabledTwoFactorAuthentication(),
            'hasPasskey' => $member->passkeys()->exists(),
            'count' => count($member->recoveryCodes()),
            'arrivedFrom' => RecoveryCodesPage::arrivedFrom($session),
            'panelUrl' => RecoveryCodesPage::panelUrl($session),
            'reauth' => ReauthMethods::of($member),
        ];
    }
}
