<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Queries;

use App\Casts\CivilDate;
use App\Features\GroupCalendar\CalendarWindow;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Collection;

/** What stands on the days of a window in groups whose calendar the caller has let the viewer into. */
class CalendarItems
{
    /** Of each kind: past that a table of days says nothing any more, and the page would grow without end. */
    public const MOST = 500;

    /**
     * @param  list<int>  $groupIds
     * @return array{entries: Collection<int, GroupCalendarEntry>, events: Collection<int, GroupEvent>, cut: bool}
     */
    public function __invoke(array $groupIds, CalendarWindow $window, int $most = self::MOST): array
    {
        $entries = GroupCalendarEntry::query()
            ->whereIntegerInRaw('group_id', $groupIds)
            // The lower bound says nothing the next line does not; it is what the index can begin at.
            ->where('start_date', '>=', CivilDate::format($window->from->copy()->subDays(GroupCalendarEntry::MAX_DAYS)))
            ->where('start_date', '<=', CivilDate::format($window->to))
            ->where('end_date', '>=', CivilDate::format($window->from))
            ->with(['member.avatar.file', 'editor.avatar.file'])
            ->orderBy('start_date')->orderBy('start_time')->orderBy('id')
            ->limit($most + 1)
            ->get();

        $events = Feature::GroupEvent->enabled()
            ? GroupEvent::query()
                ->select(['id', 'group_id', 'name', 'open_date', 'open_time', 'area'])
                ->whereIntegerInRaw('group_id', $groupIds)
                ->whereBetween('open_date', [CivilDate::format($window->from), CivilDate::format($window->to)])
                ->orderBy('open_date')->orderBy('open_time')->orderBy('id')
                ->limit($most + 1)
                ->get()
            : new Collection;

        return [
            'entries' => $entries->take($most),
            'events' => $events->take($most),
            'cut' => $entries->count() > $most || $events->count() > $most,
        ];
    }
}
