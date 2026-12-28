<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Queries;

use App\Models\Group;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Whom a to-do of a group can be given to, but for the reader, whom the form offers as "me". */
final class AssignablePeople
{
    /** As many as a list to pick from can hold. Of a larger group a part of the name is asked for. */
    public const MOST = 200;

    /** @return Collection<int, Member> one more than MOST where there are more */
    public function __invoke(Group $group, Member $viewer, string $name = ''): Collection
    {
        return Member::query()
            ->whereIn('members.id', DB::table('group_members')->where('group_id', $group->getKey())->select('member_id'))
            ->whereKeyNot($viewer->getKey())
            ->when($name !== '', fn ($members) => SearchCollation::whereContains($members, 'members.name', $name))
            ->tap(fn ($members) => SearchCollation::orderBy($members, 'members.name'))
            ->orderBy('members.id')
            ->limit(self::MOST + 1)
            ->get(['members.id', 'members.name', 'members.owner_member_id']);
    }
}
