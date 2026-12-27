<?php

declare(strict_types=1);

namespace App\Features\Member\Queries;

use App\Features\Block\BlockLookup;
use App\Models\Group;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use App\Support\SearchInput;
use App\Support\SearchInputRejected;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Members by a part of their name, among everyone, one member's friends or one group: the member search, the friend list and the
 * group's list of members in one, each hiding and ordering as its screen does (docs/internals/mcp.md, "Finding a member").
 */
class NamedMembers
{
    public const PER_PAGE = 50;

    /**
     * Callers have checked that the viewer may see `$friendsOf`. A row carries `group_role` when a group is asked for.
     *
     * @return LengthAwarePaginator<int, Member>
     *
     * @throws SearchInputRejected
     */
    public function __invoke(Member $viewer, string $name, ?Member $friendsOf, ?Group $group, int $page): LengthAwarePaginator
    {
        SearchInput::ensureLength($name);
        SearchInput::ensureVaried([$name]);

        $query = Member::query()->select('members.*');
        if ($name !== '') {
            SearchCollation::whereContains($query, 'members.name', $name);
        }

        if ($group !== null) {
            $query->join('group_members', 'group_members.member_id', '=', 'members.id')
                ->where('group_members.group_id', $group->getKey())
                ->addSelect('group_members.role as group_role')
                ->orderByDesc('group_members.role')
                ->orderBy('group_members.id');
        } elseif ($friendsOf !== null) {
            $query->join('friendships', 'friendships.friend_id', '=', 'members.id')
                ->where('friendships.member_id', $friendsOf->getKey())
                ->orderByDesc('friendships.created_at')
                ->orderByDesc('friendships.friend_id');
        } else {
            BlockLookup::excludeOwnersBlockingViewer($query, $viewer, 'members.id');
            $query->orderByDesc('members.created_at')->orderByDesc('members.id');
        }

        return $query->paginate(self::PER_PAGE, page: $page);
    }
}
