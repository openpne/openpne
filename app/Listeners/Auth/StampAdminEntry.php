<?php

declare(strict_types=1);

namespace App\Listeners\Auth;

use App\Auth\AdminEntry;
use App\Features\Auth\ExternalSignInController;
use App\Http\Middleware\SignInThroughProxy;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Auth\Events\Login;

/**
 * Every member login fires `Login` only once its last proof has passed, so the panel does not ask
 * again right after one headed there; a login headed elsewhere leaves it asking, and so does one on an
 * access proxy's word, for which nobody typed anything just now
 * (docs/internals/administrators.md, "The panel's entry").
 */
class StampAdminEntry
{
    public function handle(Login $event): void
    {
        if ($event->guard !== 'member' || ! $event->user instanceof Member
            || request()->attributes->has(SignInThroughProxy::SIGNING_IN)
            || request()->attributes->get(ExternalSignInController::SIGNING_IN) === true
            || ! AdminEntry::stampOnTheWay(app('session.store'), $event->user)) {
            return;
        }

        SecurityLog::event('admin.entered', ['member_id' => $event->user->getKey(), 'via' => 'login']);
    }
}
