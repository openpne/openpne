<?php

namespace App\Auth;

use RuntimeException;

/** Thrown before anything of the reset is committed. */
class PasswordResetLinkUnusable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The password reset link was used, replaced or withdrawn.');
    }
}
