<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Models\Member;
use App\Models\PasswordPage;
use SensitiveParameter;

/** The page the operator printed, asked for again under the lock. */
final readonly class PageAuthority implements PasswordAuthority
{
    public function __construct(#[SensitiveParameter] private string $token) {}

    public function spend(Member $locked): void
    {
        if (PasswordPage::usable($this->token)->whereKey($locked->getKey())->delete() !== 1) {
            throw new PasswordResetLinkUnusable;
        }
    }
}
