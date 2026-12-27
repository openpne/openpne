<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Queries;

use App\Casts\CivilDate;
use App\Features\GroupCalendar\CalendarWindow;
use App\Features\GroupCalendar\Repeat;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** What stands on the days of a window in groups whose calendar the caller has let the viewer into, and of one member's own. */
class CalendarItems
{
    /** Of each kind: past that a table of days says nothing any more, and the page would grow without end. */
    public const MOST = 500;

    /**
     * @param  list<int>  $groupIds
     * @param  Member|null  $own  whose own entries to add
     * @return array{entries: Collection<int, GroupCalendarEntry>, days: array<int, list<string>>, events: Collection<int, GroupEvent>, cut: bool}
     */
    public function __invoke(array $groupIds, CalendarWindow $window, ?Member $own = null): array
    {
        $once = $this->once($groupIds, $window)->limit(self::MOST + 1)->get();
        $repeating = $this->repeating($groupIds, $window)->limit(self::MOST + 1)->get();
        if ($own !== null) {
            // Asked for apart: with "or" between the two no index would serve both.
            $once = $once->concat($this->once($own, $window)->limit(self::MOST + 1)->get());
            $repeating = $repeating->concat($this->repeating($own, $window)->limit(self::MOST + 1)->get());
            [$once, $repeating] = [$once->sortBy('start_date')->values(), $repeating->sortBy('start_date')->values()];
        }
        $events = $this->events($groupIds, $window, self::MOST + 1);
        $days = [];
        $entries = $once->take(self::MOST)->concat($repeating->take(self::MOST))->filter(function (GroupCalendarEntry $entry) use ($window, &$days): bool {
            // One that began before the window may still reach into it.
            return ($days[$entry->getKey()] = $entry->daysWithin($window->from->copy()->subDays($entry->daysMore()), $window->to)) !== [];
        });

        return [
            'entries' => $entries,
            'days' => $days,
            'events' => $events->take(self::MOST),
            'cut' => $once->count() > self::MOST || $repeating->count() > self::MOST || $events->count() > self::MOST,
        ];
    }

    /**
     * The year of the first thing planned. What comes back every year is left out: a birthday is often
     * written down for the day of birth.
     *
     * @param  list<int>  $groupIds
     */
    public function firstYear(array $groupIds, ?Member $own = null): ?int
    {
        $first = fn (Builder $entries): ?string => $entries
            ->where(fn (Builder $q) => $q->whereNull('repeats')->orWhere('repeats', '!=', Repeat::Year->value))
            ->toBase()->min('start_date');
        $days = array_filter([
            $first(GroupCalendarEntry::query()->whereIntegerInRaw('group_id', $groupIds)),
            $own === null ? null : $first(GroupCalendarEntry::query()->where('owner_id', $own->getKey())),
            Feature::GroupEvent->enabled() ? GroupEvent::query()->whereIntegerInRaw('group_id', $groupIds)->toBase()->min('open_date') : null,
        ]);

        return $days === [] ? null : (int) substr(min($days), 0, 4);
    }

    /**
     * What the list of the next few is made of, of each kind the soonest: one that is under way takes a single place, as
     * long ones would keep tomorrow off the list for as long as they run, and those of once, or once a year, are there whatever comes back before them.
     *
     * @return array{entries: Collection<int, GroupCalendarEntry>, days: array<int, list<string>>, events: Collection<int, GroupEvent>, cut: bool}
     */
    public function next(int $groupId, CalendarWindow $window, int $count): array
    {
        $from = CivilDate::format($window->from);
        $entries = $this->once([$groupId], $window)->where('start_date', '<', $from)->reorder('end_date')->orderBy('id')->limit(1)->get()
            ->concat($this->once([$groupId], $window)->where('start_date', '>=', $from)->limit($count)->get())
            ->concat($this->repeating([$groupId], $window)->limit(self::MOST)->get())
            ->keyBy(fn (GroupCalendarEntry $entry): int => (int) $entry->getKey());

        $times = $entries->toBase()->flatMap(fn (GroupCalendarEntry $entry) => array_map(
            fn (string $day): array => ['id' => (int) $entry->getKey(), 'day' => $day, 'time' => $entry->start_time ?? '', 'more' => $entry->daysMore(), 'rare' => $entry->repeats === null || $entry->repeats === Repeat::Year],
            $entry->daysWithin($window->from->copy()->subDays($entry->daysMore()), $window->to),
        ));
        [$underWay, $coming] = $times->partition(fn (array $time): bool => $time['day'] < $window->from->format('Y-m-d'));
        $ends = fn (array $time): string => date('Y-m-d', (int) strtotime("{$time['day']} +{$time['more']} days"));
        $coming = $coming->sortBy([['day', 'asc'], ['time', 'asc'], ['id', 'asc']]);
        $days = $underWay->sortBy($ends)->take(1)
            ->concat($coming->take($count))
            ->concat($coming->where('rare', true)->take($count))
            ->unique(fn (array $time): string => "{$time['id']} {$time['day']}")
            ->groupBy('id')->map(fn ($times): array => $times->pluck('day')->all())->all();

        return [
            'entries' => $entries->only(array_keys($days)),
            'days' => $days,
            'events' => $this->events([$groupId], $window, $count),
            'cut' => false,
        ];
    }

    /**
     * @param  list<int>|Member  $of  groups, or the member whose own to read
     * @return Builder<GroupCalendarEntry>
     */
    private function once(array|Member $of, CalendarWindow $window): Builder
    {
        return $this->entries($of, $window)
            ->whereNull('repeats')
            // The lower bound says nothing the next line does not; it is what the index can begin at.
            ->where('start_date', '>=', CivilDate::format($window->from->copy()->subDays(GroupCalendarEntry::MAX_DAYS)))
            ->where('end_date', '>=', CivilDate::format($window->from));
    }

    /**
     * Those that may have a time in the window; which days, {@see GroupCalendarEntry::daysWithin()} says.
     *
     * @param  list<int>|Member  $of  groups, or the member whose own to read
     * @return Builder<GroupCalendarEntry>
     */
    private function repeating(array|Member $of, CalendarWindow $window): Builder
    {
        return $this->entries($of, $window)
            ->whereNotNull('repeats')
            ->where(fn (Builder $until) => $until->whereNull('repeats_until')
                ->orWhere('repeats_until', '>=', CivilDate::format($window->from))
                // Of several days, the last time may still reach in.
                ->orWhere(fn (Builder $long) => $long->whereColumn('end_date', '>', 'start_date')
                    ->where('repeats_until', '>=', CivilDate::format($window->from->copy()->subDays(GroupCalendarEntry::MAX_DAYS)))));
    }

    /**
     * @param  list<int>|Member  $of  groups, or the member whose own to read
     * @return Builder<GroupCalendarEntry>
     */
    private function entries(array|Member $of, CalendarWindow $window): Builder
    {
        return GroupCalendarEntry::query()
            ->when(
                $of instanceof Member,
                fn (Builder $q) => $q->where('owner_id', $of->getKey()),
                fn (Builder $q) => $q->whereIntegerInRaw('group_id', $of),
            )
            ->where('start_date', '<=', CivilDate::format($window->to))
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
}
