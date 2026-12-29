<?php

declare(strict_types=1);

namespace App\Listeners\Auth;

use App\Auth\External\AccountWatch;
use App\Models\Member;
use Illuminate\Auth\Events\Login;

/** A member logged out as their account was stopped elsewhere is back, and so are their AI connections. */
final class ReleaseAiConnections
{
    public function handle(Login $event): void
    {
        if ($event->guard === 'member' && $event->user instanceof Member) {
            AccountWatch::signedIn($event->user);
        }
    }
}
