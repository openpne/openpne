<?php

namespace App\Features\GroupEvent\Queries;

use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\GroupEvent;
use App\Models\Member;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The participants who can open the event, less whoever changed it. A block does not narrow this: the
 * notice is about where the recipient has said they will be, and names nobody
 * (docs/internals/notifications.md, "Broadcast fan-out").
 */
class EventArrangementRecipients
{
    /**
     * @param  list<int>  $seated  who got a place from the waiting list by the same edit
     * @return Builder<Member>
     */
    public function query(GroupEvent $event, int $editorId, CarbonInterface $changedAt, array $seated = []): Builder
    {
        return Member::query()
            ->whereKeyNot($editorId)
            ->whereIntegerNotInRaw('id', $seated)
            ->where('is_login_rejected', false)
            ->whereIn('id', DB::table('group_event_members')
                ->where('group_event_id', $event->getKey())
                // Whoever joined while the job waited had already read the new ones.
                ->where(fn (QueryBuilder $query) => $query->whereNull('created_at')->orWhere('created_at', '<=', $changedAt))
                ->select('member_id'))
            // GroupEventAccess::canViewEvent in SQL: leaving a group keeps the member on the roster.
            ->when(
                $event->group->topic_read_access === TopicReadAccess::MembersOnly,
                fn (Builder $query) => $query->whereIn('id', DB::table('group_members')
                    ->where('group_id', $event->group_id)
                    ->select('member_id')),
            );
    }

    /** The same answer for one member, asked again when a queued notice is delivered. */
    public static function includes(GroupEvent $event, Member $member): bool
    {
        return ! $member->is_login_rejected
            && $event->isParticipant($member)
            && GroupEventAccess::canViewEvent($event, $member);
    }
}
