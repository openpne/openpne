<?php

namespace App\Features\GroupEvent;

use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Actions\SetWaiting;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Http\Controllers\Controller;
use App\Models\GroupEvent;
use Illuminate\Http\RedirectResponse;

/** Modern's join and cancel buttons, and the waiting list on both surfaces (docs/internals/group-boards.md, "Taking part in an event"). */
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

    public function wait(GroupEvent $event, SetWaiting $waiting): RedirectResponse
    {
        return $this->setWaiting($event, $waiting, true);
    }

    public function stopWaiting(GroupEvent $event, SetWaiting $waiting): RedirectResponse
    {
        return $this->setWaiting($event, $waiting, false);
    }

    private function setWaiting(GroupEvent $event, SetWaiting $set, bool $waiting): RedirectResponse
    {
        $back = redirect()->route('group.events.show', $event);

        try {
            $in = $set($this->viewer(), $event, $waiting);
        } catch (GroupEventActionException $e) {
            return $back->with('error', $e->reason->rosterMessage() ?? abort(404));
        }

        return $back->with('status', match (true) {
            // The place came free before the press.
            $in => __('You are taking part in this event.'),
            $waiting => __('You joined the waiting list.'),
            default => __('You left the waiting list.'),
        });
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
