<?php

namespace App\Features\Member;

use App\Compat\RouteParityRegistry;
use Illuminate\Http\Response;

/** Classic's set-up page, only ever the answer to a POST (docs/internals/security.md, "Member two-factor authentication"). */
final class MfaSetupPage
{
    /** @param  array{qrCode: string, secret: string, version: int}  $setup */
    public static function classic(array $setup, ?string $grant, ?string $codeError = null): Response
    {
        return response()->view('member.mfa-setup', [
            'setup' => $setup,
            'grant' => $grant,
            'codeError' => $codeError,
            'layout' => RouteParityRegistry::layout('member.config'),
        ], $codeError === null ? 200 : 422);
    }
}
