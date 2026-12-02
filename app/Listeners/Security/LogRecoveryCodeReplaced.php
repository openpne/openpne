<?php

namespace App\Listeners\Security;

use App\Support\SecurityLog;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Laravel\Fortify\Events\RecoveryCodeReplaced;

/** After-commit so the audit record follows the code's actual fate: a code spent in a transaction that rolls back leaves no "code used" record. */
class LogRecoveryCodeReplaced implements ShouldHandleEventsAfterCommit
{
    public function handle(RecoveryCodeReplaced $event): void
    {
        // A member spent a recovery code — at the login challenge or when disabling two-factor from
        // settings — never log $event->code.
        SecurityLog::event('mfa.recovery_code_used', [
            'guard' => 'member',
            'member_id' => $event->user->getAuthIdentifier(),
        ]);
    }
}
