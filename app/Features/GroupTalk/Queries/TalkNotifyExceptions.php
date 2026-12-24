<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Queries;

use App\Models\Member;
use App\Support\Database\SearchCollation;
use App\Support\Feature;
use Illuminate\Support\Facades\DB;

/**
 * The rooms the member chose a level for. Empty while the unit is off: the choice survives the switch, but a room with no talk screen to open
 * is not an exception to offer.
 */
class TalkNotifyExceptions
{
    /** @return list<array{id: int, name: string, level: string}> */
    public function __invoke(Member $viewer): array
    {
        if (! Feature::GroupTalk->enabled()) {
            return [];
        }

        return DB::table('group_members')
            ->join('groups', 'groups.id', '=', 'group_members.group_id')
            ->where('group_members.member_id', (int) $viewer->getKey())
            ->whereNotNull('group_members.talk_notify_level')
            // By name rather than by activity, with the id breaking ties so the order is stable
            // across engines.
            ->tap(fn ($q) => SearchCollation::orderBy($q, 'groups.name'))
            ->orderBy('groups.id')
            ->get(['groups.id', 'groups.name', 'group_members.talk_notify_level'])
            ->map(fn (object $row): array => ['id' => (int) $row->id, 'name' => (string) $row->name, 'level' => (string) $row->talk_notify_level])
            ->all();
    }
}
