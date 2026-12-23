<?php

namespace App\Features\GroupEvent;

use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Http\Controllers\Controller;
use App\Models\GroupEvent;
use Illuminate\Http\RedirectResponse;

/** Modern's join and cancel buttons (docs/internals/group-boards.md, "Taking part in an event"). */
class GroupEventParticipationController extends Controller
{
    public function store(GroupEvent $event, SetParticipation $participation): RedirectResponse
    {
        return $this->set($event, $participation, joining: true);
    }

    public function delete(GroupEvent $event, SetParticipation $participation): RedirectResponse
    {
        return $this->set($event, $participation, joining: false);
    }

    private function set(GroupEvent $event, SetParticipation $participation, bool $joining): RedirectResponse
    {
        $back = redirect()->route('group.events.show', $event);

        try {
            $participation($this->viewer(), $event, $joining);
        } catch (GroupEventActionException $e) {
            return $back->with('error', $e->reason->rosterMessage() ?? abort(404));
        }

        return $back->with('status', $joining ? __('You joined the event.') : __('You left the event.'));
    }
}
