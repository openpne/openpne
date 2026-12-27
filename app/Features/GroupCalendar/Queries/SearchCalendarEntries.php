<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar\Queries;

use App\Casts\CivilDate;
use App\Features\Search\Data\SearchPage;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use App\Support\Stream\StreamCursor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The entries of the groups the viewer is in, and those of their own, that hold every term in the title, the place or the note, as the calendar of
 * every group shows them. By the day and not by when they were written, the latest first: what is planned, then what goes on
 * repeating, which stands at today, then what is over.
 */
class SearchCalendarEntries
{
    /**
     * @param  non-empty-list<string>  $terms  as SearchDiaries::terms() splits them
     * @param  int  $window  how many entries one request reads, found or not
     * @return SearchPage<GroupCalendarEntry>
     */
    public function __invoke(Member $viewer, array $terms, ?StreamCursor $before, int $window, int $perPage): SearchPage
    {
        $today = CivilDate::format(CarbonImmutable::now()->startOfDay());
        $entries = GroupCalendarEntry::query()->fromSub(
            GroupCalendarEntry::query()->toBase()
                ->where(fn ($q) => $q->whereIn('group_id', DB::table('group_members')->where('member_id', $viewer->getKey())->pluck('group_id'))
                    ->orWhere('owner_id', $viewer->getKey()))
                // The day an entry is listed by: a repeat that goes on, today, so that it stands neither at the day it once began nor above every plan.
                ->select('*')->selectRaw('case when repeats is null or start_date > ? then start_date when repeats_until < ? then repeats_until else ? end as place_day', [$today, $today, $today]),
            'group_calendar_entries',
        )
            ->when($before !== null, fn (Builder $q) => $this->beyond($q, $before, '<'))
            ->orderByDesc('place_day')->orderByDesc('id');

        $last = (clone $entries)->select(['id', 'place_day'])->offset($window - 1)->limit(2)->get();
        $edge = $last->count() === 2 ? $this->cursor($last->first()) : null;
        if ($edge !== null) {
            $this->beyond($entries, $edge, '>=');
        }
        foreach ($terms as $term) {
            $entries->where(function (Builder $q) use ($term): void {
                SearchCollation::whereContains($q, 'title', $term);
                SearchCollation::orWhereContains($q, 'place', $term);
                SearchCollation::orWhereContains($q, 'note', $term);
            });
        }

        $found = $entries->with(['group.image', 'member.avatar.file'])->limit($perPage + 1)->get();
        $full = $found->count() > $perPage;
        $found = $found->take($perPage);

        return new SearchPage($found, $full ? $this->cursor($found->last()) : $edge, $full ? null : $edge?->at);
    }

    /** At noon: the offset a cursor writes has no seconds, which some zones once had, and midnight could fall back a day. */
    private function cursor(GroupCalendarEntry $entry): StreamCursor
    {
        return new StreamCursor(CarbonImmutable::parse((string) $entry->getAttribute('place_day'))->setTime(12, 0), (int) $entry->getKey());
    }

    /**
     * A day is compared as it is written ({@see CivilDate}), so not by StreamWindow, which compares instants.
     *
     * @param  Builder<GroupCalendarEntry>  $query
     * @param  '<'|'>='  $side
     * @return Builder<GroupCalendarEntry>
     */
    private function beyond(Builder $query, StreamCursor $cursor, string $side): Builder
    {
        $day = CivilDate::format($cursor->at);

        return $query->where(fn (Builder $q) => $q->where('place_day', $side[0], $day)
            ->orWhere(fn (Builder $tie) => $tie->where('place_day', $day)->where('id', $side, $cursor->id)));
    }
}
