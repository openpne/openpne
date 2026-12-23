<?php

namespace App\Features\Member\Actions;

use App\Auth\SessionRevocation;
use App\Features\Member\UndoableRegistrations;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Password;

/** What every change of a member's address does at once; the caller holds the member's row locked and has judged the address. */
class ReplaceMemberEmail
{
    /** @throws UniqueConstraintViolationException when another member holds the address */
    public function __invoke(Member $locked, string $newEmail): void
    {
        // Keyed by the address, so it is voided before the swap (docs/internals/text-comparison.md, "Identifiers").
        Password::broker(config('fortify.passwords'))->deleteToken($locked);

        $locked->forceFill(['email' => $newEmail])->save();

        EmailChangeRequest::where('member_id', $locked->getKey())->delete();
        UndoableRegistrations::forget($locked);

        SessionRevocation::revokeMember($locked);
    }
}
