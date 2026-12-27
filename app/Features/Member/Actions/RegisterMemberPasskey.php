<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\PasskeyRegistrationBinding;
use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Features\Member\SecondFactorUndoLink;
use App\Features\Member\UndoableRegistrations;
use App\Models\Member;
use App\Models\Vendor\Passkey;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\Aaguids;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\AttestedCredentialData;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

class RegisterMemberPasskey
{
    use MintsRecoveryCodes, SyncsCallerInstance;

    /** The `passkeys.credential_id` column width; webauthn-lib itself allows ids up to 1023 bytes. */
    private const CREDENTIAL_ID_MAX = 512;

    public function __construct(private readonly StorePasskey $store) {}

    /**
     * Returns the passkey, the fingerprint of the recovery codes minted when it is the member's
     * first second factor, and the link that takes the registration back.
     *
     * @return array{Passkey, string|null, SecondFactorUndoLink}
     *
     * @throws ReauthGrantRefused
     */
    public function __invoke(Member $viewer, PublicKeyCredential $credential, PublicKeyCredentialCreationOptions $options, Session $keep, ?string $grantId): array
    {
        $this->refuseOverlongCredentialId($credential);
        $name = $this->deriveName($credential);

        [$passkey, $fresh, $fingerprint, $undo] = DB::transaction(function () use ($viewer, $name, $credential, $options, $keep, $grantId): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();

            // An AI account has no session to reach here; the refusal is defense in depth, so a
            // credential-less row never gains a credential.
            abort_if($fresh->isAiAccount(), 403);

            if (! SessionCredential::stillHolds($keep, $fresh)) {
                throw new AuthenticationException;
            }

            ReauthGrants::claim($keep, $fresh, ReauthPurpose::PasskeyAdd, PasskeyRegistrationBinding::subject($options), $grantId);

            $firstFactor = ! $fresh->holdsSecondFactor();
            $passkey = ($this->store)($fresh, $name, $credential, $options);
            $fingerprint = $firstFactor ? $this->mintRecoveryCodes($fresh) : null;

            // Sessions opened on the password alone end once it no longer signs in alone
            // (docs/internals/security.md, "Member passkeys").
            if ($firstFactor) {
                SessionRevocation::revokeMember($fresh, $keep);
            }

            return [$passkey, $fresh, $fingerprint, UndoableRegistrations::record($fresh, $passkey)];
        }, attempts: 3);

        $this->syncCaller($viewer, $fresh);

        return [$passkey, $fingerprint, $undo];
    }

    /**
     * Where the passkey is kept, which is what the member recognises it by; empty when the
     * authenticator withholds its AAGUID or the bundled table does not know it, and the screen
     * calls that one "passkey" (docs/internals/security.md, "Member passkeys").
     */
    private function deriveName(PublicKeyCredential $credential): string
    {
        $aaguid = (string) ($this->attestedCredentialData($credential)?->aaguid ?? '');

        return $aaguid === '' || $aaguid === Aaguids::unknown() ? '' : (Aaguids::labelFor($aaguid) ?? '');
    }

    /** The stored id is the attested one inside the attestation object, not the JSON `rawId`. */
    private function refuseOverlongCredentialId(PublicKeyCredential $credential): void
    {
        $attested = $this->attestedCredentialData($credential)?->credentialId;

        if ($attested !== null && strlen(Base64UrlSafe::encodeUnpadded($attested)) > self::CREDENTIAL_ID_MAX) {
            throw ValidationException::withMessages(['credential' => __('Unable to register this passkey.')]);
        }
    }

    private function attestedCredentialData(PublicKeyCredential $credential): ?AttestedCredentialData
    {
        $response = $credential->response;

        return $response instanceof AuthenticatorAttestationResponse
            ? $response->attestationObject->authData->attestedCredentialData
            : null;
    }
}
