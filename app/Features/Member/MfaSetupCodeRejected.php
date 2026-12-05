<?php

namespace App\Features\Member;

use RuntimeException;

/** A wrong code against a live set-up grant, which may show the same set-up again (docs/internals/security.md, "Member two-factor authentication"). */
final class MfaSetupCodeRejected extends RuntimeException
{
    /** @param  array{qrCode: string, secret: string, version: int}  $setup */
    public function __construct(public readonly array $setup)
    {
        parent::__construct('The authenticator app code is incorrect.');
    }
}
