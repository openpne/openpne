<?php

declare(strict_types=1);

namespace App\Features\GroupEvent\Queries;

use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** The events not over yet, the soonest first: of one board the caller has let the viewer into, or of their joined groups. */
class UpcomingGroupEvents
{
    public const PER_PAGE = 20;

    /** @return LengthAwarePaginator<int, GroupEvent> */
    public function __invoke(Member $viewer, ?Group $group, int $page): LengthAwarePaginator
    {
        // The ids first and the counts after (docs/internals/ordering.md, "Counts after the cut").
        $ids = GroupEvent::query()
            ->select('id')
            ->when(
                $group !== null,
                fn ($events) => $events->where('group_id', $group->getKey()),
                fn ($events) => $events->whereIn('group_id', GroupMember::query()->where('member_id', $viewer->getKey())->select('group_id')),
            )
            // GroupEvent::isClosed() in SQL; around a clock change at midnight the two can differ by that hour.
            ->where('open_date', '>=', now()->subDay()->toDateTimeString())
            ->orderBy('open_date')
            ->orderBy('open_time')
            ->orderBy('id')
            ->paginate(self::PER_PAGE, page: $page);

        return $ids->setCollection(GroupEvent::query()
            ->whereIn('id', $ids->getCollection()->modelKeys())
            ->withCount(['comments', ...GroupEvent::HEADS])
            ->orderBy('open_date')
            ->orderBy('open_time')
            ->orderBy('id')
            ->get());
    }
}
