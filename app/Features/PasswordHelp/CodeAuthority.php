<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Models\Member;
use App\Models\PasswordCode;
use SensitiveParameter;

/** The member's own code, which works once and is replaced as it is used. */
final class CodeAuthority implements PasswordAuthority
{
    public ?string $newCode = null;

    public function __construct(#[SensitiveParameter] private readonly string $code) {}

    public function matches(Member $member): bool
    {
        return PasswordCode::usable()->whereKey($member->getKey())->where('code_hash', PasswordHelp::hash($this->code))->exists();
    }

    public function spend(Member $locked): void
    {
        if (PasswordCode::usable()->whereKey($locked->getKey())->where('code_hash', PasswordHelp::hash($this->code))->delete() !== 1) {
            throw new PasswordResetLinkUnusable;
        }
        $this->newCode = PasswordHelp::makeCode($locked);
    }
}
