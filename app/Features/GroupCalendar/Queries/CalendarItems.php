<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Queries;

use App\Casts\CivilDate;
use App\Features\GroupCalendar\CalendarWindow;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Builder;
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
    public function __invoke(array $groupIds, CalendarWindow $window): array
    {
        return $this->answer($this->entries($groupIds, $window)->limit(self::MOST + 1)->get(), $this->events($groupIds, $window, self::MOST + 1));
    }

    /**
     * The next few: one that is under way takes a single place, as long ones would keep tomorrow off the list for
     * as long as they run.
     *
     * @return array{entries: Collection<int, GroupCalendarEntry>, events: Collection<int, GroupEvent>, cut: bool}
     */
    public function next(int $groupId, CalendarWindow $window, int $count): array
    {
        $from = CivilDate::format($window->from);
        $underWay = $this->entries([$groupId], $window)->where('start_date', '<', $from)->reorder('end_date')->orderBy('id')->limit(1)->get();
        $coming = $this->entries([$groupId], $window)->where('start_date', '>=', $from)->limit($count)->get();

        return $this->answer($underWay->concat($coming), $this->events([$groupId], $window, $count));
    }

    /**
     * @param  list<int>  $groupIds
     * @return Builder<GroupCalendarEntry>
     */
    private function entries(array $groupIds, CalendarWindow $window): Builder
    {
        return GroupCalendarEntry::query()
            ->whereIntegerInRaw('group_id', $groupIds)
            // The lower bound says nothing the next line does not; it is what the index can begin at.
            ->where('start_date', '>=', CivilDate::format($window->from->copy()->subDays(GroupCalendarEntry::MAX_DAYS)))
            ->where('start_date', '<=', CivilDate::format($window->to))
            ->where('end_date', '>=', CivilDate::format($window->from))
            ->with(['member.avatar.file', 'editor.avatar.file'])
            ->orderBy('start_date')->orderBy('start_time')->orderBy('id');
    }

    /**
     * @param  list<int>  $groupIds
     * @return Collection<int, GroupEvent>
     */
    private function events(array $groupIds, CalendarWindow $window, int $limit): Collection
    {
        return Feature::GroupEvent->enabled()
            ? GroupEvent::query()
                ->select(['id', 'group_id', 'name', 'open_date', 'open_time', 'area'])
                ->whereIntegerInRaw('group_id', $groupIds)
                ->whereBetween('open_date', [CivilDate::format($window->from), CivilDate::format($window->to)])
                ->orderBy('open_date')->orderBy('open_time')->orderBy('id')
                ->limit($limit)
                ->get()
            : new Collection;
    }

    /**
     * @param  Collection<int, GroupCalendarEntry>  $entries
     * @param  Collection<int, GroupEvent>  $events
     * @return array{entries: Collection<int, GroupCalendarEntry>, events: Collection<int, GroupEvent>, cut: bool}
     */
    private function answer(Collection $entries, Collection $events): array
    {
        return [
            'entries' => $entries->take(self::MOST),
            'events' => $events->take(self::MOST),
            'cut' => $entries->count() > self::MOST || $events->count() > self::MOST,
        ];
    }
}
