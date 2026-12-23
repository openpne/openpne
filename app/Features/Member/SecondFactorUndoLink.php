<?php

declare(strict_types=1);

namespace App\Features\Member;

use SensitiveParameter;

/** What the mail about a registered second factor needs, read under the lock it was registered in. */
final readonly class SecondFactorUndoLink
{
    public function __construct(#[SensitiveParameter] public string $rawToken, public ?string $email) {}
}
