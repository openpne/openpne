<?php

namespace App\Features\Member\Actions;

use App\Auth\SessionRevocation;
use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Rules\NewEmailAddress;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

/**
 * The `members.email` unique index is the final TOCTOU guard: the write throws and the caller voids
 * the dead pending row.
 *
 * @return Member|null null when the pending change was voided before commit
 *
 * @throws UniqueConstraintViolationException
 */
class ConfirmEmailChange
{
    public function __invoke(EmailChangeRequest $pending): ?Member
    {
        return DB::transaction(function () use ($pending): ?Member {
            // The member's row before the pending one, the order a password change and an email-change request take them in.
            $member = Member::whereKey($pending->member_id)->lockForUpdate()->first();
            $locked = $member === null ? null : EmailChangeRequest::where('token', $pending->token)
                ->where('member_id', $member->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }

            if (! NewEmailAddress::accepts($locked->new_email)) {
                $locked->delete();

                return null;
            }

            // Keyed by the address, so it is voided before the swap (docs/internals/text-comparison.md, "Identifiers").
            Password::broker(config('fortify.passwords'))->deleteToken($member);

            $member->forceFill(['email' => $locked->new_email])->save();

            $locked->delete();

            // An email change does not rotate the password hash, so evicting the member's other
            // sessions assumes the database session driver.
            SessionRevocation::revokeMember($member);

            return $member;
        });
    }
}
