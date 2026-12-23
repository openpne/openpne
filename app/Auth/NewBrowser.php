<?php

declare(strict_types=1);

namespace App\Auth;

use App\Models\KnownBrowser;

/** A sign-in from a browser the member had not signed in from. */
final readonly class NewBrowser
{
    public function __construct(
        public KnownBrowser $row,
        /** False where the member has been told another way (docs/internals/security.md, "Sign-in notices"). */
        public bool $mail,
    ) {}
}
