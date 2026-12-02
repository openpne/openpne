<?php

namespace App\Console\Commands;

use App\Auth\SessionRevocation;
use App\Features\Member\Actions\ForceDisableMemberMfa;
use App\Models\Member;
use App\Notifications\Member\MfaDisabledNotification;
use App\Support\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * See docs/internals/security.md, "Member two-factor authentication".
 */
class DisableMemberMfaCommand extends Command
{
    protected $signature = 'openpne:member:disable-mfa {email : The member email address}';

    protected $description = 'Remove every second factor of a member: the authenticator app, passkeys and recovery codes (lockout recovery)';

    public function handle(ForceDisableMemberMfa $forceDisable): int
    {
        $email = mb_strtolower(Str::trim((string) $this->argument('email')));

        $member = Member::where('email', $email)->first();
        if ($member === null) {
            $this->error("Member [{$email}] not found.");

            return self::FAILURE;
        }

        // Clearing a pending set-up removes no second factor, so it neither logs nor alerts.
        if ($forceDisable($member)) {
            // Log before the alert: the fallible enqueue must not suppress the audit record.
            SecurityLog::event('mfa.disabled', ['guard' => 'member', 'member_id' => $member->getKey(), 'via' => 'cli']);
            $member->notify(new MfaDisabledNotification($member->locale ?? config('app.locale')));
        }

        $this->info(SessionRevocation::applies()
            ? "Every second factor of member [{$email}] has been removed and their sessions revoked."
            : "Every second factor of member [{$email}] has been removed. Their sessions were not ended, because the session driver is not database.");

        return self::SUCCESS;
    }
}
