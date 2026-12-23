<?php

declare(strict_types=1);

namespace App\Features\Auth\Actions;

use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;

/** The caller authorizes; nothing here checks the actor. */
class StopInviteLink
{
    /** Whether the link was still there to stop. */
    public function __invoke(InviteLink $link, Member $actor): bool
    {
        $stopped = DB::transaction(function () use ($link): bool {
            // Ahead of the link, the order CompleteRegistration locks them in.
            RegistrationToken::where('invite_link_id', $link->getKey())->delete();

            return InviteLink::whereKey($link->getKey())->delete() > 0;
        }, attempts: 3);

        if ($stopped) {
            SecurityLog::event('invite_link.stopped', [
                'invite_link_id' => (int) $link->getKey(),
                'member_id' => (int) $link->member_id,
                'actor' => (int) $actor->getKey(),
            ]);
        }

        return $stopped;
    }
}
