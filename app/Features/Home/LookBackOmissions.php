<?php

declare(strict_types=1);

namespace App\Features\Home;

use App\Features\Home\Data\SourceRef;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The posts left out of the review of a year, by the word of who wrote them or of an administrator. The post itself
 * is untouched (docs/internals/home-issues.md, "The year in review").
 */
final class LookBackOmissions
{
    private const TABLE = 'look_back_omissions';

    public static function mayOmit(Member $viewer, Diary|TimelinePost|GroupTopic|GroupEvent|GroupMessage $source): bool
    {
        return (int) $source->member_id === (int) $viewer->getKey() || $viewer->canAccessAdmin();
    }

    public static function add(SourceRef $source): void
    {
        DB::table(self::TABLE)->insertOrIgnore(['source_type' => $source->type, 'source_id' => $source->id]);
    }

    public static function remove(SourceRef $source): void
    {
        DB::table(self::TABLE)->where('source_type', $source->type)->where('source_id', $source->id)->delete();
    }

    /**
     * @param  array<string, list<int>>  $ids  by source type
     * @return array<string, true> those of them taken off, as `type:id`
     */
    public static function among(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $query = DB::table(self::TABLE);
        foreach ($ids as $type => $of) {
            $query->orWhere(fn (Builder $q) => $q->where('source_type', $type)->whereIn('source_id', $of));
        }

        return $query->get()->mapWithKeys(fn (object $row): array => [new SourceRef($row->source_type, (int) $row->source_id)->key() => true])->all();
    }
}
