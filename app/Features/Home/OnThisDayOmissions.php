<?php

declare(strict_types=1);

namespace App\Features\Home;

use App\Features\Home\Data\SourceRef;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The posts that never come back on the front page, by the word of who wrote them or of an administrator. The post itself
 * is untouched (docs/internals/home-issues.md, "On this day").
 */
final class OnThisDayOmissions
{
    private const TABLE = 'on_this_day_omissions';

    public static function mayOmit(Member $viewer, Diary|TimelinePost|GroupTopic|GroupEvent $source): bool
    {
        return $viewer->is($source->member) || $viewer->canAccessAdmin();
    }

    public static function add(SourceRef $source): void
    {
        DB::table(self::TABLE)->insertOrIgnore(['source_type' => $source->type, 'source_id' => $source->id]);
    }

    public static function remove(SourceRef $source): void
    {
        DB::table(self::TABLE)->where('source_type', $source->type)->where('source_id', $source->id)->delete();
    }

    /** @param  string  $idColumn  qualified id column on the query's table */
    public static function exclude(Builder $query, string $sourceType, string $idColumn): void
    {
        $query->whereNotExists(fn (Builder $sub) => $sub->select(DB::raw(1))
            ->from(self::TABLE)
            ->where('source_type', $sourceType)
            ->whereColumn('source_id', $idColumn));
    }
}
