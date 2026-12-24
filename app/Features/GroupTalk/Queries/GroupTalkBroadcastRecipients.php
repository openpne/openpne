<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\Block\BlockLookup;
use App\Features\GroupTalk\TalkNotifyLevel;
use App\Features\GroupTalk\TalkReadCursor;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Notifications\Settings\NotificationKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * A quieted room is filtered in SQL as well as at delivery, so a quiet room is not walked member by member on a
 * site that notifies about every message.
 */
class GroupTalkBroadcastRecipients
{
    /**
     * @param  list<int>  $excludeIds  the members the message mentioned, snapshotted at dispatch time
     * @return Builder<Member>
     */
    public function viewers(Group $group, Member $author, array $excludeIds = []): Builder
    {
        $query = Member::query()
            ->whereKeyNot($author->getKey())
            ->where('is_login_rejected', false)
            ->whereIn('id', DB::table('group_members')
                ->where('group_id', $group->getKey())
                ->where(fn (QueryBuilder $level) => TalkNotifyLevelScope::notQuiet($level))
                ->select('member_id'));

        if ($excludeIds !== []) {
            $query->whereNotIn('id', $excludeIds);
        }

        BlockLookup::excludeBlockedBetween($query, $author, 'members.id');

        return $query;
    }

    /**
     * A row on either channel counts as an opt-in, and so does the room set to every message — what a site whose default is off broadcasts to,
     * instead of walking the whole membership to decide that nobody wants it.
     *
     * @param  Builder<Member>  $audience
     * @return Builder<Member>
     */
    public function restrictToOptedIn(Builder $audience, Group $group, NotificationKind $kind): Builder
    {
        $optedIn = fn (QueryBuilder $rows) => $rows
            ->from('member_notification_settings')
            ->whereColumn('member_notification_settings.member_id', 'members.id')
            ->where('kind', $kind->value)
            ->where('is_enabled', true);

        // The OR has MySQL walk the room, where the opt-ins alone lead the query.
        return $this->wantingAll($group)->exists()
            ? $audience->where(fn (Builder $either) => $either->whereExists($optedIn)->orWhereIn('members.id', $this->wantingAll($group)->select('member_id')))
            : $audience->whereExists($optedIn);
    }

    /** The memberships of those who chose every message for this room. */
    public function wantingAll(Group $group): QueryBuilder
    {
        return DB::table('group_members')
            ->where('group_id', $group->getKey())
            ->where('talk_notify_level', TalkNotifyLevel::All->value);
    }

    /**
     * Leaves out whoever has read the room as far as $message: a member with the room open sees it arrive.
     *
     * @param  Builder<Member>  $audience
     * @return Builder<Member>
     */
    public function restrictToUnread(Builder $audience, GroupMessage $message): Builder
    {
        return $audience->whereIn('id', TalkReadCursor::behind(
            (int) $message->group_id,
            CarbonImmutable::instance($message->created_at),
            (int) $message->getKey(),
        )->select('member_id'));
    }
}
