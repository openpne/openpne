<?php

namespace App\Features\Member\Serializers;

use App\Features\Member\RecoveryCodesPage;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;

/** The codes themselves are not here: each surface takes them from `RecoveryCodesPage::revealedCodes()`. */
class MemberRecoveryCodesSerializer
{
    /** @return array{hasTotp: bool, hasPasskey: bool, count: int, arrivedFrom: 'passkey'|'mfa'|null} */
    public static function state(Member $member, Session $session): array
    {
        return [
            'hasTotp' => $member->hasEnabledTwoFactorAuthentication(),
            'hasPasskey' => $member->passkeys()->exists(),
            'count' => count($member->recoveryCodes()),
            'arrivedFrom' => RecoveryCodesPage::arrivedFrom($session),
        ];
    }
}
