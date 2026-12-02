<?php

namespace App\Features\Member\Actions;

use App\Features\Member\RecoveryCodesPage;
use App\Models\Member;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;

trait MintsRecoveryCodes
{
    /** `$locked` must be the member row read FOR UPDATE in the caller's transaction. */
    private function mintRecoveryCodes(Member $locked): string
    {
        app(GenerateNewRecoveryCodes::class)($locked);

        return RecoveryCodesPage::fingerprint($locked);
    }
}
