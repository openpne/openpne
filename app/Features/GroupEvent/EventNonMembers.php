<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Features\Post\PostAccess;
use App\Models\GroupEvent;
use App\Models\GroupEventNonMember;
use App\Models\Member;

/** Who reads the names of those without an account (docs/internals/group-boards.md, "People without an account"). */
final class EventNonMembers
{
    /** For one event, so that a page can list them all. */
    public const MAX = 300;

    public const NAME_MAX = 100;

    /** @return array{count: int, people: list<array{id: int, name: string, slotId: int|null}>|null} people: null for who may not see them */
    public static function shownTo(GroupEvent $event, Member $viewer): array
    {
        if (! PostAccess::canEdit($viewer, $event)) {
            return ['count' => $event->nonMembers()->count(), 'people' => null];
        }

        $people = $event->nonMembers()->orderBy('id')->get()
            ->map(static fn (GroupEventNonMember $person): array => ['id' => (int) $person->getKey(), 'name' => $person->name, 'slotId' => $person->group_event_slot_id])->values()->all();

        return ['count' => count($people), 'people' => $people];
    }
}
