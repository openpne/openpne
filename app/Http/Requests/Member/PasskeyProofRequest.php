<?php

namespace App\Http\Requests\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Features\Member\ReauthPasskeyController;
use App\Http\Requests\Concerns\LimitsCredentialLength;
use App\Http\Requests\Concerns\RewordsUnreadableCredential;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Http\Requests\PasskeyVerificationRequest;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\PublicKeyCredentialRequestOptions;

class PasskeyProofRequest extends PasskeyVerificationRequest
{
    use LimitsCredentialLength;
    use RewordsUnreadableCredential;

    /**
     * The purpose and slot are the ones whose challenge the assertion signed, never this request's body
     * (docs/internals/security.md, "Grants"). A slot older than the controller's replay marker is refused, since nothing would stop its second use.
     *
     * @return array{options: PublicKeyCredentialRequestOptions, purpose: ReauthPurpose, grant: bool, subject: ?string, token: ?string, member: int, login: ?string}
     */
    public function ceremony(): array
    {
        $slots = [
            [$this->session()->pull(ReauthPasskeyController::GRANT_SLOT), true],
            [$this->session()->pull(ReauthPasskeyController::OPTIONS_SLOT), false],
        ];
        $response = $this->credential()->response;
        $challenge = $response instanceof AuthenticatorAssertionResponse ? $response->clientDataJSON->challenge : '';

        foreach ($slots as [$slot, $grant]) {
            $ceremony = $this->readSlot($slot, $grant);
            if ($ceremony !== null && $challenge !== '' && hash_equals($ceremony['options']->challenge, $challenge)) {
                return $ceremony;
            }
        }

        throw ValidationException::withMessages([
            'credential' => __('Passkey verification session expired. Please try again.'),
        ]);
    }

    /** @return array{options: PublicKeyCredentialRequestOptions, purpose: ReauthPurpose, grant: bool, subject: ?string, token: ?string, member: int, login: ?string}|null */
    private function readSlot(mixed $slot, bool $grant): ?array
    {
        if (! is_array($slot) || ! is_string($slot['options'] ?? null) || ! is_int($slot['at'] ?? null)) {
            return null;
        }

        $purpose = is_string($slot['purpose'] ?? null) ? ReauthPurpose::tryFrom($slot['purpose']) : null;
        $age = now()->getTimestamp() - $slot['at'];
        $shaped = ($slot['v'] ?? null) === ReauthPasskeyController::SLOT_SHAPE
            && array_key_exists('subject', $slot) && is_int($slot['member'] ?? null) && array_key_exists('login', $slot);

        if ($purpose === null || $age < 0 || $age > ReauthPasskeyController::CEREMONY_SECONDS || ! $shaped) {
            return null;
        }

        return [
            'options' => WebAuthn::fromJson($slot['options'], PublicKeyCredentialRequestOptions::class),
            'purpose' => $purpose,
            'grant' => $grant,
            'subject' => is_string($slot['subject'] ?? null) ? $slot['subject'] : null,
            'token' => is_string($slot['token'] ?? null) ? $slot['token'] : null,
            'member' => $slot['member'],
            'login' => is_string($slot['login']) ? $slot['login'] : null,
        ];
    }
}
