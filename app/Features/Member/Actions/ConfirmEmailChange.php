<?php

namespace App\Features\Member\Actions;

use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Rules\NewEmailAddress;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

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
    public function __construct(private readonly ReplaceMemberEmail $replace) {}

    public function __invoke(EmailChangeRequest $pending): ?Member
    {
        return DB::transaction(function () use ($pending): ?Member {
            // The member's row before the pending one, the order an email-change request takes them in.
            $member = Member::whereKey($pending->member_id)->lockForUpdate()->first();
            $locked = $member === null ? null : EmailChangeRequest::where('token', $pending->token)
                ->where('member_id', $member->getKey())->lockForUpdate()->first();
            if ($member === null || $locked === null || ! $locked->isLiveFor($member)) {
                return null;
            }

            if (! NewEmailAddress::accepts($locked->new_email)) {
                $locked->delete();

                return null;
            }

            ($this->replace)($member, $locked->new_email);

            return $member;
        });
    }
}
