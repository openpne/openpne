<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\Notifications\EventParticipationRow;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use Illuminate\Support\Facades\DB;

/** An administrator's removal: tells nobody but who gets the place from the waiting list, and works on a closed or past event too. */
class RemoveParticipant
{
    public function __construct(private readonly EventParticipationRow $row, private readonly EventWaitingList $waiting) {}

    public function __invoke(GroupEventMember $participation): void
    {
        DB::transaction(function () use ($participation): void {
            $event = GroupEvent::whereKey($participation->group_event_id)->lockForUpdate()->first();
            $member = $participation->member;
            $participation->delete();
            if ($event !== null && $member !== null) {
                $this->row->forget($event, $member);
            }
        });
        $this->waiting->fill((int) $participation->group_event_id);
    }
}
