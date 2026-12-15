<?php

namespace App\View\Components\Gadget;

use App\Features\Timeline\Queries\ClassicRowReactions;
use App\Features\Timeline\Queries\HomeFeed;
use App\Features\Timeline\Queries\RecentReplies;
use App\Models\Member;
use Illuminate\Contracts\View\View;

/** The whole SNS's recent timeline (home; subject = viewer). */
class TimelineAll extends TimelineBox
{
    /** @param array<string, mixed> $config */
    public function __construct(
        HomeFeed $feed,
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
            $this->keep($feed($subject, null, $this->limit));
            $this->pollFrom('timeline.index.rows');
        }
        $this->attachInlineReplies($recentReplies, $rowReactions);
    }

    public function render(): View
    {
        return view('components.gadget.timeline-all');
    }
}
