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
    ) {
        $this->posts = collect();
        if ($subject !== null) {
            // Taken before the list is read, so a post committed while it is read is polled for.
            $floor = FriendFeed::pollFloor();
            $this->posts = $feed->take($subject, self::limit($config));
            $this->pollUrl = route('timeline.friend.rows', ['after' => (string) $floor]);
        }
        $this->attachInlineReplies($recentReplies, $rowReactions);
    }

    public function render(): View
    {
        return view('components.gadget.timeline-friend');
    }
}
