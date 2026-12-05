<?php

namespace App\Features\Member\Actions;

use App\Models\Member;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

/**
 * Call inside the transaction that holds the member row lock, once the caller refused a confirmed
 * factor. A pending secret is rotated in place, since the confirm claims a grant bound to the new one
 * (docs/internals/security.md, "Member two-factor authentication").
 */
class EnableMemberMfa
{
    public function __construct(private readonly EnableTwoFactorAuthentication $enable) {}

    public function __invoke(Member $locked): void
    {
        $codes = $locked->getAttribute('two_factor_recovery_codes');
        ($this->enable)($locked, true);

        // Fortify mints codes here, but only a first second factor, once confirmed or registered,
        // mints them (docs/internals/security.md, "Member two-factor authentication").
        $locked->forceFill(['two_factor_recovery_codes' => $codes, 'mfa_setup_version' => (int) $locked->mfa_setup_version + 1])->save();
    }
}
