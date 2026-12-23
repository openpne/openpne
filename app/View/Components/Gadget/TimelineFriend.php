<?php

namespace App\View\Components\Gadget;

use App\Features\Timeline\Queries\ClassicRowReactions;
use App\Features\Timeline\Queries\FriendFeed;
use App\Features\Timeline\Queries\RecentReplies;
use App\Models\Member;
use Illuminate\Contracts\View\View;

/** The viewer and their friends' recent timeline (home; subject = viewer). */
class TimelineFriend extends TimelineBox
{
    /** @param array<string, mixed> $config */
    public function __construct(
        FriendFeed $feed,
        RecentReplies $recentReplies,
        ClassicRowReactions $rowReactions,
        public ?Member $subject = null,
        public array $config = [],
        public ?string $partId = null,
        public int $limit = 0,
    ) {
        $this->limit = self::limit($config);
        $this->posts = collect();
        if ($subject !== null) {
            // Taken before the list is read, so a post committed while it is read is polled for.
            $floor = FriendFeed::pollFloor();
            $page = $feed($subject, null, $this->limit);
            $this->keep($page);
            $this->pollUrl = route('timeline.friend.rows', ['after' => (string) FriendFeed::pollStart($page, $this->limit, $floor)]);
        }
        $this->attachInlineReplies($recentReplies, $rowReactions);
    }

    public function render(): View
    {
        return view('components.gadget.timeline-friend');
    }
}
