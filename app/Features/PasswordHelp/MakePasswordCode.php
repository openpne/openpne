<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Auth\SessionCredential;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

final class MakePasswordCode
{
    use VerifiesReauthProof;

    /** @return string the code, readable this one time */
    public function __invoke(Member $viewer, ReauthProof $proof, Session $session): string
    {
        return DB::transaction(function () use ($viewer, $proof, $session): string {
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($session, $locked)) {
                throw new AuthenticationException;
            }
            $this->verifyReauthProof($locked, $proof, $session);

            return PasswordHelp::makeCode($locked);
        });
    }
}
