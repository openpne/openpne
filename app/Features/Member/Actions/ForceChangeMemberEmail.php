<?php

namespace App\Features\Member\Actions;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Models\Member;
use App\Notifications\Member\EmailChangedByOperatorNotification;
use App\Rules\NewEmailAddress;
use App\Support\SecurityLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * With no proof asked of the member or of the new address, so for the command line only: from the admin
 * panel it would open any account to an administrator (docs/internals/security.md, "Lockout recovery").
 */
class ForceChangeMemberEmail
{
    public function __construct(private readonly ReplaceMemberEmail $replace) {}

    public function __invoke(Member $member, string $newEmail): MemberEmailChange
    {
        $newEmail = Str::lower(Str::trim($newEmail));
        if (! NewEmailAddress::accepts($newEmail)) {
            throw new InvalidArgumentException('A member only takes an address NewEmailAddress accepts.');
        }

        $oldEmail = '';
        $locale = null;
        try {
            $result = DB::transaction(function () use ($member, $newEmail, &$oldEmail, &$locale): MemberEmailResult {
                $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();
                $refusal = match (true) {
                    $locked === null => MemberEmailResult::MemberGone,
                    $locked->isAiAccount() => MemberEmailResult::AiAccount,
                    $locked->withdrawal_started_at !== null => MemberEmailResult::Withdrawing,
                    // By bytes: an upgraded address differing in case or outer whitespace is still replaced.
                    $locked->email === $newEmail => MemberEmailResult::AlreadyTheirs,
                    Member::whereRaw('lower(email) = ?', [$newEmail])->whereKeyNot($locked->getKey())->exists() => MemberEmailResult::AddressInUse,
                    default => null,
                };
                if ($refusal !== null) {
                    return $refusal;
                }

                $oldEmail = (string) $locked->email;
                $locale = $locked->locale;
                ($this->replace)($locked, $newEmail);

                return MemberEmailResult::Changed;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            return new MemberEmailChange(MemberEmailResult::AddressInUse); // taken since the check above
        }

        if ($result !== MemberEmailResult::Changed) {
            return new MemberEmailChange($result);
        }

        // Recorded before the fallible send, so a dead queue cannot hide the record.
        app(RecordAdminOperation::class)(AdminOperationType::MemberEmailChanged, null, (int) $member->getKey());
        rescue(fn () => SecurityLog::event('email.changed', [
            'guard' => 'member',
            'member_id' => $member->getKey(),
            'old_email' => $oldEmail,
            'new_email' => $newEmail,
            'via' => 'cli',
        ]));

        // A stored address that differed only in case or outer whitespace reaches the mailbox that is still theirs.
        if (! in_array(Str::lower(Str::trim($oldEmail)), ['', $newEmail], true)) {
            try {
                Notification::route('mail', $oldEmail)->notify(new EmailChangedByOperatorNotification($locale ?? config('app.locale')));
            } catch (Throwable $e) {
                report($e); // the change stands, and the old address is often a dead one
            }
        }

        return new MemberEmailChange($result, $oldEmail);
    }
}
