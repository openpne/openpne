<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\EventArrangements;
use App\Features\GroupEvent\Events\EventArrangementsChanged;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\Polls\PollDraft;
use App\Features\Post\Actions\WritePost;
use App\Files\ImageEdit;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Support\BodyFormat;
use Closure;

class UpdateEvent
{
    public function __construct(private readonly WritePost $write, private readonly EventWaitingList $waiting) {}

    /**
     * @param  GroupEventFormData|Closure(GroupEvent): GroupEventFormData  $data  the whole form, or, for a change of a part
     *                                                                            of it, what makes the whole from the event as it is under the lock
     */
    public function __invoke(Member $actor, GroupEvent $event, GroupEventFormData|Closure $data, ImageEdit $images, ?PollDraft $poll = null): GroupEvent
    {
        $before = $previous = null;

        $this->write->update($actor, $event, $images, $poll, function (GroupEvent $event) use ($data, &$before): ?BodyFormat {
            $before = (new GroupEvent)->newFromBuilder($event->getAttributes());
            $data = $data instanceof Closure ? $data($before) : $data;
            $event->fill([
                'name' => $data->name,
                'body' => $data->body,
                'open_date' => $data->open_date,
                'open_date_comment' => $data->open_date_comment,
                'area' => $data->area,
                'application_deadline' => $data->application_deadline,
                'capacity' => $data->capacity,
            ]);
            if ($data->open_time !== null) {
                $event->open_time = $data->open_time ?: null;
            }
            if ($data->accepts_waiting !== null) {
                $event->accepts_waiting = $data->accepts_waiting;
            }
            if ($data->slots !== null) {
                EventSlots::save($event, $data->slots);
            }
            // Each slot has its own.
            if ($event->slots()->exists()) {
                $event->capacity = null;
            }

            return $data->format;
        }, saved: function (GroupEvent $event) use (&$before, &$previous): void {
            $previous = $this->announcedFrom($before, $event);
        });

        // A higher capacity or a later deadline.
        $seated = $this->waiting->fill((int) $event->getKey());

        // Last: on the sync queue a mail server that is down throws from here, with the edit already saved.
        if ($previous !== null) {
            EventArrangementsChanged::dispatch($event, $actor, $previous, $seated);
        }

        return $event;
    }

    /**
     * The arrangements the participants are to be told have changed, or null. Read from the row as it
     * was under the lock, not from the model the request loaded: a second press of the same save then
     * finds nothing changed. Correcting the record of an event that is over, and still is, tells nobody.
     */
    private function announcedFrom(GroupEvent $before, GroupEvent $event): ?EventArrangements
    {
        if ($before->isClosed() && $event->isClosed()) {
            return null;
        }

        $previous = EventArrangements::of($before);

        return $previous->changeTo(EventArrangements::of($event)) === null ? null : $previous;
    }
}
