<?php

namespace App\Features\Member\Serializers;

use App\Auth\Reauth\ReauthMethods;
use App\Features\Member\RecoveryCodesPage;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;

/** No secret: the QR and setup key are only in the answer that made them (docs/internals/security.md, "Member two-factor authentication"). */
class MemberMfaSerializer
{
    /** @return array<string, mixed> */
    public static function state(Member $member, Session $session): array
    {
        $version = (int) $member->mfa_setup_version;

        if (blank($member->two_factor_secret)) {
            return ['state' => 'disabled', 'version' => $version, 'reauth' => ReauthMethods::of($member), 'recoveryCodesWentWithIt' => RecoveryCodesPage::notice($session) === 'unusable'];
        }

        if ($member->two_factor_confirmed_at === null) {
            return ['state' => 'pending', 'version' => $version, 'reauth' => ReauthMethods::of($member)];
        }

        return ['state' => 'enabled', 'hasPasskey' => $member->passkeys()->exists(), 'reauth' => ReauthMethods::of($member)];
    }
}
