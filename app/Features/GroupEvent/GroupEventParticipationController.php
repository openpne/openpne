<?php

namespace App\Features\GroupEvent;

use App\Features\GroupEvent\Actions\SetParticipation;
use App\Features\GroupEvent\Actions\SetWaiting;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Http\Controllers\Controller;
use App\Models\GroupEvent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Modern's join and cancel buttons, and the waiting list on both surfaces (docs/internals/group-boards.md, "Taking part in an event"). */
class GroupEventParticipationController extends Controller
{
    public function store(Request $request, GroupEvent $event, SetParticipation $participation): RedirectResponse
    {
        return $this->set($event, $participation, joining: true, slotId: self::slotId($request));
    }

    public function delete(GroupEvent $event, SetParticipation $participation): RedirectResponse
    {
        return $this->set($event, $participation, joining: false);
    }

    public function wait(Request $request, GroupEvent $event, SetWaiting $waiting): RedirectResponse
    {
        return $this->setWaiting($event, $waiting, true, self::slotId($request));
    }

    public function stopWaiting(GroupEvent $event, SetWaiting $waiting): RedirectResponse
    {
        return $this->setWaiting($event, $waiting, false);
    }

    private static function slotId(Request $request): ?int
    {
        return isset(($sent = $request->validate(['slot_id' => ['nullable', 'integer']]))['slot_id']) ? (int) $sent['slot_id'] : null;
    }

    private function setWaiting(GroupEvent $event, SetWaiting $set, bool $waiting, ?int $slotId = null): RedirectResponse
    {
        $back = redirect()->route('group.events.show', $event);

        try {
            $in = $set($this->viewer(), $event, $waiting, $slotId);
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

    private function set(GroupEvent $event, SetParticipation $participation, bool $joining, ?int $slotId = null): RedirectResponse
    {
        $back = redirect()->route('group.events.show', $event);

        try {
            $participation($this->viewer(), $event, $joining, $slotId);
        } catch (GroupEventActionException $e) {
            return $back->with('error', $e->reason->rosterMessage() ?? abort(404));
        }

        return $back->with('status', $joining ? __('You joined the event.') : __('You left the event.'));
    }
}
