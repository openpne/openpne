<?php

declare(strict_types=1);

namespace App\Listeners\Auth;

use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Logout;

/** Whichever screen signed the member out, `SecurityHeaders` has the browser drop the pages it cached (docs/internals/sessions.md, "What the browser keeps"). */
final class MarkSignOut
{
    public const string ATTRIBUTE = 'openpne.signed_out';

    public function handle(Logout|CurrentDeviceLogout $event): void
    {
        if ($event->guard === 'member') {
            request()->attributes->set(self::ATTRIBUTE, true);
        }
    }
}
