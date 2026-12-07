<?php

namespace App\Features\Member\Actions;

use App\Models\EmailChangeRequest;

/** Idempotent, and `members.email` is never touched: only the pending row is dropped, and only while it holds the change found. */
class CancelEmailChange
{
    public function __invoke(EmailChangeRequest $pending): bool
    {
        // A re-request rewrites the row in place, so the key alone could drop the change that replaced this one.
        return EmailChangeRequest::whereKey($pending->getKey())->where('cancel_token', $pending->cancel_token)->delete() > 0;
    }
}
