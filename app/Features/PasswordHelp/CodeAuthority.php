<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\PasswordAuthority;
use App\Auth\PasswordResetLinkUnusable;
use App\Models\Member;
use App\Models\PasswordCode;
use App\Models\PasswordHelpRequest;
use SensitiveParameter;

/** The member's own code: it is replaced, and it ends whatever a helper began. */
final class CodeAuthority implements PasswordAuthority
{
    public ?string $newCode = null;

    public function __construct(#[SensitiveParameter] private readonly string $code) {}

    public function matches(Member $member): bool
    {
        return PasswordCode::whereKey($member->getKey())->where('code_hash', PasswordHelp::hash($this->code))->exists();
    }

    public function spend(Member $locked): void
    {
        if (! PasswordHelp::serves($locked) || PasswordCode::whereKey($locked->getKey())->where('code_hash', PasswordHelp::hash($this->code))->delete() !== 1) {
            throw new PasswordResetLinkUnusable;
        }
        $this->newCode = PasswordHelp::makeCode($locked);
        PasswordHelpRequest::where('member_id', $locked->getKey())->whereNull('used_at')->whereNull('stopped_at')->update(['stopped_at' => now()]);
        PasswordHelpRequest::where('member_id', $locked->getKey())->whereNotNull('used_at')->whereNull('hold_ended_at')->update(['hold_ended_at' => now()]);
    }
}
