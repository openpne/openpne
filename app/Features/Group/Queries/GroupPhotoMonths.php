<?php

declare(strict_types=1);

namespace App\Features\Group\Queries;

use App\Database\ZoneShift;
use App\Features\Group\GroupPhotoSource;
use App\Files\ImageSpec;
use App\Models\Group;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * How many pictures each month of a group holds, newest first, by the month on the site's clock that
 * the page lists them under. One that the policy of its file refuses is counted all the same.
 */
class GroupPhotoMonths
{
    public function __construct(private readonly GroupPhotos $photos) {}

    /**
     * @param  array{talk: bool, topic: bool, event: bool}  $open  GroupPlace::openSections()
     * @return list<array{year: int, month: int, count: int}>
     */
    public function __invoke(Group $group, array $open): array
    {
        $sources = array_filter(GroupPhotoSource::cases(), fn (GroupPhotoSource $source): bool => $open[$source->section()]);
        // The clock changes since the first post alone, as for a member's diaries. No comment is older than what it is on.
        $first = collect($sources)->reject->isComment()
            ->map(fn (GroupPhotoSource $source) => $this->photos->of($group, $source)->toBase()->min('created_at'))->filter()->min();
        if ($first === null) {
            return [];
        }

        $connection = DB::connection();
        $driver = $connection->getDriverName();
        $zone = ZoneShift::toWall(new DateTimeZone(date_default_timezone_get()), (string) $first, gmdate('Y-m-d H:i:s'));
        $counts = [];
        foreach ($sources as $source) {
            $posts = $this->photos->of($group, $source);
            $wall = $zone->sql($connection->getQueryGrammar()->wrap($posts->qualifyColumn('created_at')), $driver);
            $month = $driver === 'sqlite' ? "strftime('%Y-%m', {$wall})" : "DATE_FORMAT({$wall}, '%Y-%m')";
            $rows = $this->withPictures($posts)->toBase()
                ->selectRaw("{$month} as ym, count(*) as total")
                ->groupBy('ym')
                ->get();
            foreach ($rows as $row) {
                $counts[$row->ym] = ($counts[$row->ym] ?? 0) + (int) $row->total;
            }
        }
        krsort($counts);

        return array_map(fn (string $ym): array => ['year' => (int) substr($ym, 0, 4), 'month' => (int) substr($ym, 5), 'count' => $counts[$ym]], array_keys($counts));
    }

    /**
     * @param  Builder<covariant Model>  $posts
     * @return Builder<covariant Model> a row for each picture
     */
    private function withPictures(Builder $posts): Builder
    {
        $images = $posts->getModel()->images();
        $table = $images->getRelated()->getTable();

        return $posts
            ->join($table, $images->getQualifiedForeignKeyName(), '=', $posts->getModel()->getQualifiedKeyName())
            ->join('files', 'files.id', '=', "{$table}.file_id")
            ->whereNotNull($posts->qualifyColumn('created_at'))
            ->whereIn('files.type', ImageSpec::rasterMimes());
    }
}
