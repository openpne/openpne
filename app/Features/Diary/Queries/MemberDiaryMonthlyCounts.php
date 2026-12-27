<?php

namespace App\Features\Diary\Queries;

use App\Database\ZoneShift;
use App\Features\Diary\ArchivePeriod;
use App\Features\Diary\DiaryVisibilityScope;
use App\Models\Diary;
use App\Models\Member;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Per-month counts of an author's viewer-visible diaries: one row per month that has an entry,
 * newest first. A month is the site's, as in {@see ArchivePeriod}, so a month's count and its list
 * cannot diverge: the stored UTC time is moved to the site's clock before its month is read.
 */
class MemberDiaryMonthlyCounts
{
    /** @return list<array{year: int, month: int, count: int}> */
    public function __invoke(?Member $viewer, Member $owner, string $keyword = ''): array
    {
        // The clock changes of these years alone, or a zone with summer time would try some 200 on each row.
        $ends = Diary::query()->toBase()->where('member_id', $owner->getKey())->selectRaw('min(created_at) as first, max(created_at) as last')->first();
        if ($ends?->first === null) {
            return [];
        }

        $driver = DB::connection()->getDriverName();
        $wall = ZoneShift::toWall(new DateTimeZone(date_default_timezone_get()), (string) $ends->first, (string) $ends->last)
            ->sql(DB::connection()->getQueryGrammar()->wrap('created_at'), $driver);
        // strftime/DATE_FORMAT diverge across the sqlite and MySQL CI lanes (see SearchMembers::monthDayExpr).
        $ym = $driver === 'sqlite'
            ? "strftime('%Y-%m', {$wall})"
            : "DATE_FORMAT({$wall}, '%Y-%m')";

        $query = Diary::query()
            ->where('member_id', $owner->getKey())
            ->selectRaw("{$ym} as ym, count(*) as total")
            ->groupBy('ym')
            ->orderByDesc('ym');
        DiaryVisibilityScope::apply($query, $viewer, $owner);
        SearchDiaries::applyTerms($query, $keyword);

        return $query->get()->map(function ($row): array {
            [$year, $month] = explode('-', (string) $row->ym);

            return ['year' => (int) $year, 'month' => (int) $month, 'count' => (int) $row->total];
        })->all();
    }
}
