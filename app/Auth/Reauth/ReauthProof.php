<?php

namespace App\Auth\Reauth;

use SensitiveParameter;

/**
 * What a request offered, not yet a verdict: `secondFactorDemanded` and `totpLive` are request-time
 * snapshots of whether a second factor and a confirmed TOTP factor existed, which the verifier
 * re-checks under the member row lock. Null means the step-up never asks for it, so nothing is compared.
 */
final readonly class ReauthProof
{
    private function __construct(
        public bool $offered,
        public bool $viaPasskey,
        #[SensitiveParameter] public string $password,
        public ?bool $secondFactorDemanded,
        public ?bool $totpLive,
        public ?string $code,
        public ?string $recoveryCode,
        public ?ReauthPurpose $unspentPurpose = null,
        public ?string $subject = null,
    ) {}

    /** A request that was not asked to prove anything (a fresh window, an inert target). */
    public static function none(): self
    {
        return new self(false, false, '', null, null, null, null);
    }

    public static function password(#[SensitiveParameter] string $password, bool $secondFactorDemanded, bool $totpLive, ?string $code, ?string $recoveryCode): self
    {
        return new self(true, false, $password, $secondFactorDemanded, $totpLive, $code, $recoveryCode);
    }

    /**
     * It stands for the second factor too, so `$totpLive` is null unless the operation itself asks for a
     * TOTP code. With `$unspentPurpose` the verifier consumes the proof bound to `$subject` under the
     * lock; without it the request already did.
     */
    public static function passkey(?bool $totpLive, ?string $code, ?ReauthPurpose $unspentPurpose = null, ?string $subject = null): self
    {
        return new self(true, true, '', null, $totpLive, $code, null, $unspentPurpose, $subject);
    }

    public function comparesCode(): bool
    {
        return $this->totpLive === true && (string) $this->recoveryCode === '';
    }
}
