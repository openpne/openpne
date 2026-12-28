<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\Notifications\EventParticipationRow;
use App\Features\Polls\PollDraft;
use App\Features\Stickers\StickerLook;
use App\Files\PostImages;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Models\Sticker;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * One outermost PostImages::compensating() callback wraps the toggle and the comment, so a roster
 * guard, a failed image write or a commit failure rolls back both and purges the bytes already
 * written.
 */
class SubmitEventComment
{
    public function __construct(
        private readonly PostImages $images,
        private readonly SetParticipation $participation,
        private readonly CreateEventComment $comment,
        private readonly EventParticipationRow $row,
        private readonly EventWaitingList $waiting,
    ) {}

    /**
     * @param  array<int, UploadedFile>  $images
     * @param  bool|null  $asked  what the button said, joined or not; null flips what stands, as OpenPNE 3 does
     * @return bool|null the new participation state when $toggleRoster, else null (comment only)
     *
     * @throws ValidationException when the picture sticker was deleted since it was picked
     */
    public function __invoke(Member $member, GroupEvent $event, string $body, array $images, bool $toggleRoster, ?PollDraft $poll = null, StickerLook|Sticker|null $sticker = null, ?bool $asked = null): ?bool
    {
        // Commenting and RSVP share the same membership gate.
        if (! GroupEventAccess::canComment($event, $member)) {
            throw new GroupEventActionException(GroupEventActionFailure::CannotComment);
        }

        // Who gets a place by this press has joined by it: read as already in, they would be toggled out again.
        $seated = $toggleRoster && in_array((int) $member->getKey(), $this->waiting->fill((int) $event->getKey()), true);
        $joined = $this->images->compensating(function (callable $store) use ($member, $event, $body, $images, $toggleRoster, $seated, $poll, $sticker, $asked): ?bool {
            $locked = GroupEvent::whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            // Toggle before the comment persists, like OpenPNE 3: a guard failure (closed/expired/
            // full) throws here, before any image byte is written, and aborts the whole submission.
            $joined = null;
            if ($toggleRoster) {
                $joined = $asked ?? ($seated || ! $locked->isParticipant($member));
                if ($this->participation->apply($member, $locked, $joined)) {
                    $this->row->forget($locked, $member);
                }
            }
            $this->comment->persist($store, $member, $locked, $body, $images, $poll, $sticker);

            return $joined;
        });
        if ($joined === false) {
            $this->waiting->fill((int) $event->getKey());
        }

        return $joined;
    }
}
