<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Home\Data\HomeIssueWindow;
use App\Features\Home\Data\PlannedItem;
use App\Features\Home\HomeIssueLedger;
use App\Features\Home\HomeIssueSection;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Comments and RSVPs both count, because an event draws its interest in two ways and one of them is
 * silent: a gathering fifty people signed up for without saying a word is the bigger news.
 */
final class EventStoryCandidates implements StoryCandidates
{
    public function alias(): string
    {
        return (new GroupEvent)->getMorphClass();
    }

    public function __invoke(HomeIssueWindow $window, int $limit): Collection
    {
        $query = $this->readableByEveryMember();
        $window->apply($query, 'group_events.created_at');
        HomeIssueLedger::excludeFeatured($query, HomeIssueSection::Stories, $this->alias(), 'group_events.id');

        return $query
            // The sum rather than the two counts in turn, which would rank 9 comments above 1
            // comment and 50 RSVPs — every engine resolves a subquery's alias in an ORDER BY, so they
            // are not written out twice.
            ->orderByRaw('comments_count + participants_count desc')
            ->orderByDesc('group_events.created_at')
            ->orderByDesc('group_events.id')
            ->limit($limit)
            ->get()
            ->map($this->item(...));
    }

    public function recent(Member $viewer, int $limit): Collection
    {
        // A board is its group's, so a block between two members hides nothing on it.
        return $this->readableByEveryMember()
            ->orderByDesc('group_events.created_at')
            ->orderByDesc('group_events.id')
            ->limit($limit)
            ->get()
            ->map($this->item(...));
    }

    public function find(int $id): ?PlannedItem
    {
        $event = $this->readableByEveryMember()->whereKey($id)->first();

        return $event === null ? null : $this->item($event);
    }

    /** @return Builder<GroupEvent> */
    private function readableByEveryMember(): Builder
    {
        return GroupEvent::query()
            // A scalar read, not whereHas: MySQL flattens that into a join led by `groups`, and recent()
            // then sorts and counts every board entry on the site (docs/internals/ordering.md, "Counts after the cut").
            ->where(
                Group::query()->select('topic_read_access')->whereColumn('groups.id', 'group_events.group_id'),
                TopicReadAccess::Everyone->value,
            )
            ->withCount(['comments', ...GroupEvent::HEADS]);
    }

    private function item(GroupEvent $event): PlannedItem
    {
        $comments = (int) $event->comments_count;
        $participants = $event->headcount();

        return new PlannedItem(
            $this->alias(),
            (int) $event->getKey(),
            // Not those without an account: one organizer types them, and what ranks is the interest of members.
            $comments + (int) $event->participants_count,
            ['comments' => $comments, 'participants' => $participants],
            CarbonImmutable::parse($event->created_at),
        );
    }
}
