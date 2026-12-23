<?php

namespace App\Auth;

use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * The package's check without its catch, which drops the `WebauthnException`, so a refused registration
 * is logged and answered as a refused sign-in is (`bootstrap/app.php`).
 */
class StorePasskeyAttestation extends StorePasskey
{
    protected function validate(
        AuthenticatorAttestationResponse $response,
        PublicKeyCredentialCreationOptions $options
    ): CredentialRecord {
        return WebAuthn::attestationValidator()->check(
            authenticatorAttestationResponse: $response,
            publicKeyCredentialCreationOptions: $options,
            host: Passkeys::relyingPartyId(),
        );
    }
}
