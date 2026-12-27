<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\Member;

/** What allows a password to be set without the old one, used up in the transaction that sets it. */
interface PasswordAuthority
{
    /**
     * @param  Member  $locked  the row read FOR UPDATE
     *
     * @throws PasswordResetLinkUnusable
     */
    public function spend(Member $locked): void;
}
