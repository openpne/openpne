<?php

declare(strict_types=1);

namespace App\Features\GroupEvent\Queries;

use App\Features\Group\BoardReadScope;
use App\Models\GroupEvent;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The events a member is taking part in from a day on, soonest first. A row of the roster outlives
 * membership of the group, so whether the member may still read the board is asked as well.
 */
final class JoinedEventsAhead
{
    public const LIMIT = 5;

    /** @return Collection<int, GroupEvent> */
    public function __invoke(Member $member, CarbonImmutable $day, int $limit = self::LIMIT): Collection
    {
        return GroupEvent::query()
            ->whereIn('id', DB::table('group_event_members')->where('member_id', $member->getKey())->select('group_event_id'))
            // The date, not startOfDay(): where a clock change skips midnight, that is 01:00, past an
            // imported event of the day.
            ->where('open_date', '>=', $day->toDateString())
            ->tap(fn ($query) => BoardReadScope::apply($query, $member))
            ->orderBy('open_date')
            // An event without a time leads its day: null sorts first on every engine served.
            ->orderBy('open_time')
            ->orderBy('id')
            ->limit($limit)
            ->with('group.image')
            ->get()
            // After the cut (docs/internals/ordering.md, "Counts after the cut").
            ->loadCount(['comments', 'participants']);
    }
}
