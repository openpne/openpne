<?php

declare(strict_types=1);

namespace App\Features\GroupTopic\Queries;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Stream\SettledFeed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The scope of list-topics, {@see ListJoinedGroupTopics} or one board the caller has already been
 * let into, walked by id past a position (docs/internals/mcp.md, "New comments").
 */
class TopicFeedAfter
{
    /** @return array{rows: Collection<int, GroupTopic>, hasMore: bool} */
    public function __invoke(Member $viewer, ?Group $group, int $after): array
    {
        return SettledFeed::page($this->scope($viewer, $group), $after, with: ['member', 'importedAuthor', 'group'], withCount: ['comments']);
    }

    public function start(Member $viewer, ?Group $group): ?int
    {
        return SettledFeed::start($this->scope($viewer, $group));
    }

    /** @return Builder<GroupTopic> */
    private function scope(Member $viewer, ?Group $group): Builder
    {
        return $group !== null
            ? GroupTopic::query()->where('group_id', $group->getKey())
            : GroupTopic::query()->whereIn('group_id', GroupMember::query()->where('member_id', $viewer->getKey())->select('group_id'));
    }
}
