<?php

namespace App\Features\Member\Serializers;

use App\Auth\Reauth\ReauthMethods;
use App\Features\Member\MfaSetupReauth;
use App\Features\Member\RecoveryCodesPage;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Laravel\Fortify\Fortify;

/** Secret material is scoped to the state that needs it: the QR and setup key only while set-up is pending. */
class MemberMfaSerializer
{
    /** @return array<string, mixed> */
    public static function state(Member $member, Session $session): array
    {
        if (blank($member->two_factor_secret)) {
            return ['state' => 'disabled', 'recoveryCodesWentWithIt' => RecoveryCodesPage::notice($session) === 'unusable'];
        }

        if ($member->two_factor_confirmed_at === null) {
            // A data URI (not raw SVG markup) so both surfaces render it as a plain <img>.
            return [
                'state' => 'pending',
                'qrCode' => 'data:image/svg+xml;base64,'.base64_encode($member->twoFactorQrCodeSvg()),
                'secret' => Fortify::currentEncrypter()->decrypt($member->two_factor_secret),
                // The confirm form only shows a password field when the enable step's re-auth
                // window has lapsed (ConfirmMfaRequest demands it in lockstep).
                'requiresPassword' => ! MfaSetupReauth::isFresh($session),
            ];
        }

        return ['state' => 'enabled', 'hasPasskey' => $member->passkeys()->exists(), 'reauth' => ReauthMethods::of($member)];
    }
}
