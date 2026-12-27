<?php

declare(strict_types=1);

namespace App\Features\Timeline\Queries;

use App\Models\TimelinePost;
use App\Support\Stream\SettledFeed;
use Illuminate\Support\Collection;

/**
 * A thread's replies oldest first, a page at a time. Two replies to one post are saved side by side,
 * so the later id can commit first and the position to read on from is {@see SettledFeed}'s.
 */
class ThreadReplies
{
    /** @return array{rows: Collection<int, TimelinePost>, hasMore: bool, position: int} */
    public function __invoke(TimelinePost $root, int $after = 0): array
    {
        return SettledFeed::wholePage(
            TimelinePost::query()->where('in_reply_to_id', $root->getKey())->whereNotNull('created_at'),
            $after,
            with: ['member', 'images.file', 'mentions', 'pictureSticker.file'],
        );
    }
}
