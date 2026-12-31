<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\Data\GroupEventFormData;
use App\Features\GroupEvent\EventArrangements;
use App\Features\GroupEvent\Events\EventArrangementsChanged;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Files\ImageEdit;
use App\Files\PostImages;
use App\Jobs\SyncLinkCard;
use App\Models\File;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Support\BodyFormat;
use Closure;

class UpdateEvent
{
    public function __construct(private readonly PostImages $images, private readonly EventWaitingList $waiting) {}

    /**
     * Image bytes are rollback-safe: new uploads are compensated if the transaction fails, and
     * removed images' bytes are purged only after commit.
     *
     * @param  GroupEventFormData|Closure(GroupEvent): GroupEventFormData  $data  the whole form, or, for a change of a part
     *                                                                            of it, what makes the whole from the event as it is under the lock
     */
    public function __invoke(Member $actor, GroupEvent $event, GroupEventFormData|Closure $data, ImageEdit $images, ?PollDraft $poll = null): GroupEvent
    {
        if (! GroupEventAccess::canEditEvent($event, $actor)) {
            throw new GroupEventActionException(GroupEventActionFailure::CannotEdit);
        }

        $previous = null;
        $removedFiles = $this->images->compensating(function (callable $store) use ($event, $data, $images, &$previous, $poll): array {
            // Serialize concurrent edits of this event: the free-slot read below and the inserts must
            // not interleave with another edit, or both could claim the same slot (number is not
            // unique) or push past the image cap.
            $locked = GroupEvent::whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            // A save writes only what differs from the model, and the one loaded before the lock can be older than another save.
            $event->setRawAttributes($locked->getAttributes(), sync: true);
            if ($data instanceof Closure) {
                $data = $data($locked);
            }

            // edited_at marks a name or body change; an edit never lifts the event on the board.
            $contentChanged = $event->name !== $data->name || $event->body !== $data->body;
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
            // An op3 body keeps its format regardless of input: op3 is a migration-only format with no
            // author-facing editor, so an edit must never convert it (invariant, not just validation).
            if ($data->format !== null && $event->format !== BodyFormat::Op3) {
                $event->format = $data->format;
            }
            if ($contentChanged) {
                $event->edited_at = now();
            }
            // Detached in the same write as the body it was derived from, so a reader in between
            // never sees the new text under the old card.
            $event->clearLinkCardIfBodyChanged();
            if ($data->slots !== null) {
                EventSlots::save($event, $data->slots);
            }
            // Each slot has its own.
            if ($event->slots()->exists()) {
                $event->capacity = null;
            }
            $event->save();
            CreatePoll::in($event, $poll);
            $previous = $locked === null ? null : $this->announcedFrom($locked, $event);

            // This event's images only — an id from another event is ignored — and their Files are
            // purged after commit.
            $removed = $event->images()->whereKey($images->removals)->with('file')->get();
            File::disown(...$removed->pluck('file')->filter());
            $event->images()->whereKey($removed->modelKeys())->delete();

            // Recheck the count under the lock: the request validated against the pre-lock state,
            // so a concurrent edit could leave too few slots.
            $used = $event->images()->pluck('number')->all();
            $free = array_values(array_diff(range(1, PostImages::MAX_IMAGES), $used));
            if (count($images->additions) > count($free)) {
                throw new GroupEventActionException(GroupEventActionFailure::TooManyImages);
            }
            foreach ($images->additions as $index => $upload) {
                $file = $store($upload, 'groupEvent', (int) $event->getKey());
                $event->images()->create(['file_id' => $file->getKey(), 'number' => $free[$index]]);
            }

            return $removed->pluck('file')->filter()->values()->all();
        });

        foreach ($removedFiles as $file) {
            $file->delete();
        }

        SyncLinkCard::for($event);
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
