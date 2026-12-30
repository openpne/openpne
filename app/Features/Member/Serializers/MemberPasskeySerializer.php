<?php

namespace App\Features\Member\Serializers;

use App\Auth\Reauth\PasskeyRegistrationBinding;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthMethods;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\WaysIn;
use App\Features\Member\RecoveryCodesPage;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use Illuminate\Contracts\Session\Session;
use Laravel\Passkeys\Support\WebAuthn;

class MemberPasskeySerializer
{
    /** @return array<string, mixed> */
    public static function state(Member $member, Session $session): array
    {
        $passkeys = $member->passkeys()->oldest('id')->get();

        return [
            'passkeys' => $passkeys->map(fn (Passkey $passkey): array => [
                'id' => $passkey->getKey(),
                'name' => $passkey->name === '' ? null : $passkey->name,
                'synced' => self::isSynced($passkey),
                'deviceBound' => ! self::canSync($passkey),
                'createdAt' => $passkey->created_at?->toIso8601String(),
                'lastUsedAt' => $passkey->last_used_at?->toIso8601String(),
            ])->all(),
            // The only passkey there is then.
            'onlyWayIn' => $passkeys->count() === 1 && WaysIn::isLastPasskey($member, (int) $passkeys->sole()->getKey()),
            'deviceBoundOnly' => $passkeys->isNotEmpty() && $passkeys->every(fn (Passkey $passkey): bool => ! self::canSync($passkey)),
            'remakeRecoveryCodes' => RecoveryCodesPage::notice($session) === 'remake',
            'reauth' => ReauthMethods::of($member),
        ];
    }

    /**
     * The registration a Classic check returned to, while its grant can still be claimed.
     *
     * @return array{grant: string, options: array<string, mixed>}|null
     */
    public static function continuation(Member $member, Session $session): ?array
    {
        $options = PasskeyRegistrationBinding::held($session);
        $grant = $options === null ? null : ReauthGrants::pending($session, $member, ReauthPurpose::PasskeyAdd, PasskeyRegistrationBinding::subject($options));

        return $grant === null || $options === null ? null : ['grant' => $grant->id, 'options' => WebAuthn::toBrowserArray($options)];
    }

    /** The WebAuthn backup-state flag as last seen from the authenticator (registration or a later assertion). */
    private static function isSynced(Passkey $passkey): bool
    {
        return (bool) ($passkey->credential['backupStatus'] ?? false);
    }

    /**
     * The backup-eligibility flag, which says what the credential may do rather than what it has
     * done: a key that is eligible but not yet backed up must not be called device-bound.
     */
    private static function canSync(Passkey $passkey): bool
    {
        return (bool) ($passkey->credential['backupEligible'] ?? false);
    }
}
