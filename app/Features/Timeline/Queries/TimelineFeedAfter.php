<?php

declare(strict_types=1);

namespace App\Features\Timeline\Queries;

use App\Features\Post\PostScope;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Stream\SettledFeed;
use Illuminate\Support\Collection;

/** The audience of {@see HomeFeed}, walked by id past a position (docs/internals/mcp.md, "New comments"). */
class TimelineFeedAfter
{
    /** @return array{rows: Collection<int, TimelinePost>, hasMore: bool} */
    public function __invoke(Member $viewer, int $after): array
    {
        // Written so that no index answers it: MariaDB otherwise sorts every post after a position far back.
        $posts = TimelinePost::query()->whereRaw('coalesce(timeline_posts.in_reply_to_id, 0) = 0')->whereNotNull('created_at');
        PostScope::readable($posts, $viewer, Feature::Friend->enabled());

        return SettledFeed::page($posts, $after, with: ['member', 'images.file', 'mentions'], withCount: ['replies']);
    }
}
