<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use App\Support\Feature;
use Laravel\Mcp\Request;

abstract class GroupCalendarTool extends McpTool
{
    protected const REFUSED = 'No such group, message or entry — or it is not yours to read or change.';

    public function features(): array
    {
        return [Feature::GroupCalendar];
    }

    protected static function entryId(Request $request): int
    {
        return (int) $request->validate(['entry_id' => ['required', 'integer', 'min:1']])['entry_id'];
    }

    /** The named entry where the member may change it, as they may every one of a calendar they write in. */
    protected static function writable(Member $member, int $id): ?GroupCalendarEntry
    {
        $entry = GroupCalendarEntry::find($id);

        return $entry?->group !== null && GroupCalendarAccess::canWrite($entry->group, $member) ? $entry : null;
    }
}
