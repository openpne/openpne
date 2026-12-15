<?php

namespace App\View\Components\Gadget;

use App\Features\Timeline\Queries\ClassicRowReactions;
use App\Features\Timeline\Queries\RecentReplies;
use App\Features\Timeline\Queries\RowsPage;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\View\Component;

/**
 * Shared base for the OpenPNE 3 timeline gadgets: holds the posts each concrete kind renders through
 * the Classic timeline's shared _post partial. Each kind injects its own query and picks the subject.
 */
abstract class TimelineBox extends Component
{
    /** @var Collection<int, TimelinePost> */
    public Collection $posts;

    /** The load-more cursor, null when the rows end here. */
    public ?string $olderCursor = null;

    /** The rows route to ask for what is posted above the first row, null when the box does not poll. */
    public ?string $pollUrl = null;

    /** @var array<int, list<array{emoji: string, count: int, mine: bool}>> */
    public array $timelineReactions = [];

    /** @var array<int, list<array{id: int, name: string}>> */
    public array $timelineFriendReactors = [];

    /** @var list<string> */
    public array $reactionVocabulary = [];

    /** @param array<string, mixed> $config */
    protected static function limit(array $config): int
    {
        return min(RowsPage::MAX, max(1, (int) ($config['limit'] ?? RowsPage::DEFAULT)));
    }

    /** @param  StreamPage<TimelinePost>  $page */
    protected function keep(StreamPage $page): void
    {
        $this->posts = $page->rows;
        $this->olderCursor = $page->olderCursor()?->__toString();
    }

    /** @param  array<string, mixed>  $params */
    protected function pollFrom(string $route, array $params = []): void
    {
        $head = $this->posts->first();
        $this->pollUrl = route($route, [...$params, 'after' => (string) ($head === null ? StreamCursor::origin() : StreamCursor::of($head))]);
    }

    /**
     * The gadgets render the screens' `_post` partial, so they load what it reads. The reply load is
     * skipped when there are no rows: the empty case is a plain `collect()`, not an Eloquent collection.
     */
    protected function attachInlineReplies(RecentReplies $recentReplies, ClassicRowReactions $rowReactions): void
    {
        if ($this->posts instanceof EloquentCollection) {
            $recentReplies($this->posts);
        }
        /** @var Member|null $viewer */
        $viewer = auth()->user();
        [
            'timelineReactions' => $this->timelineReactions,
            'timelineFriendReactors' => $this->timelineFriendReactors,
            'reactionVocabulary' => $this->reactionVocabulary,
        ] = $rowReactions($viewer, $this->posts);
    }
}
