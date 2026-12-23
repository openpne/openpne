<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\Notifications\EventParticipationRow;
use App\Models\GroupEvent;
use App\Models\GroupEventMember;
use Illuminate\Support\Facades\DB;

/** An administrator's removal: tells nobody, and works on a closed or past event too. */
class RemoveParticipant
{
    public function __construct(private readonly EventParticipationRow $row) {}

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
    }
}
