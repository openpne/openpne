<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FindsMemberArgument;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Member\Actions\ForceDisableMemberMfa;
use App\Notifications\Member\MfaDisabledNotification;
use App\Support\SecurityLog;
use Illuminate\Console\Command;

/**
 * See docs/internals/security.md, "Member two-factor authentication".
 */
class DisableMemberMfaCommand extends Command
{
    use FindsMemberArgument;

    protected $signature = 'openpne:member:disable-mfa {member : The member\'s id, login ID or email address}';

    protected $description = 'Remove every second factor of a member, recovery codes included (lockout recovery)';

    public function handle(ForceDisableMemberMfa $forceDisable): int
    {
        $given = $this->shownMemberArgument();
        $member = $this->memberArgument();
        if ($member === null) {
            $this->error("Member [{$given}] not found.");

            return self::FAILURE;
        }

        // Clearing a pending set-up removes no second factor, so it neither logs nor alerts.
        if ($forceDisable($member)) {
            // Recorded before the enqueue, whose failure is reported: the factors are gone by now.
            app(RecordAdminOperation::class)(AdminOperationType::MemberMfaDisabled, null, (int) $member->getKey());
            SecurityLog::event('mfa.disabled', ['guard' => 'member', 'member_id' => $member->getKey(), 'via' => 'cli']);
            rescue(fn () => $member->notify(new MfaDisabledNotification($member->locale ?? config('app.locale'))));
        }

        $this->info("Every second factor of member [{$given}] has been removed and their sessions revoked.");

        return self::SUCCESS;
    }
}
