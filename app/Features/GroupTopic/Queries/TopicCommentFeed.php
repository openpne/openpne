<?php

declare(strict_types=1);

namespace App\Features\GroupTopic\Queries;

use App\Features\Group\BoardReadScope;
use App\Models\Group;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\Stream\SettledFeed;
use Illuminate\Support\Collection;

class TopicCommentFeed
{
    /**
     * A given group narrows the readable boards rather than replacing them, so the caller need not have checked it.
     *
     * @return array{rows: Collection<int, GroupTopicComment>, hasMore: bool}
     */
    public function __invoke(Member $viewer, ?Group $group, ?int $after): array
    {
        return SettledFeed::page(
            GroupTopicComment::query()
                ->whereHas('topic', function ($topic) use ($viewer, $group): void {
                    BoardReadScope::apply($topic, $viewer);
                    $topic->when($group !== null, fn ($topic) => $topic->where('group_id', $group->getKey()));
                })
                ->with(['member', 'topic.group'])
                ->withCount(['pictures', 'nonPictures']),
            $after,
        );
    }
}
