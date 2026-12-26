<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Actions;

use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Features\GroupTalk\TalkReactionVersion;
use App\Features\GroupTalk\TalkWriteLock;
use App\Models\GroupCalendarEntry;
use App\Models\GroupMessage;
use App\Models\Member;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** An entry made from a talk message, which then says that it is in the calendar. */
class AddMessageToCalendar
{
    /**
     * @return GroupMessage|null the message as it now stands, or null where it has been deleted; an entry made by this
     *                           very call is its `calendarEntry`, `wasRecentlyCreated`
     */
    public function __invoke(Member $author, GroupMessage $message, CalendarEntryData $data): ?GroupMessage
    {
        if (! GroupCalendarAccess::canWrite($message->group, $author)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($author, $message, $data): ?GroupMessage {
            if (! TalkWriteLock::hold($message)) {
                return null;
            }
            $made = null;
            // Somebody was first, or it is a second press: what is there stands. The hold above is what keeps two
            // apart; a locking read of a row that is not there would lock the index for every other group.
            if (! GroupCalendarEntry::query()->where('group_message_id', $message->getKey())->exists()) {
                $made = $message->group->calendarEntries()->create([
                    'member_id' => $author->getKey(),
                    'group_message_id' => $message->getKey(),
                    ...$data->columns(),
                ]);
                TalkReactionVersion::bump($message);
            }

            $now = GroupMessage::query()->find($message->getKey());

            return $made === null ? $now : $now?->setRelation('calendarEntry', $made);
        }, attempts: 3);
    }
}
