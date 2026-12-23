<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Features\Home\Actions\PublishHomeIssue;
use App\Features\Home\Data\HomeIssueWindow;
use App\Features\Home\Data\HydratedIssue;
use App\Features\Home\Data\PlannedItem;
use App\Features\Home\HomeIssueSection;
use App\Models\HomeIssueItem;
use App\Models\Member;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What the front page lists until the first issue: the newest stories and the rooms talked in, live
 * and never stored (docs/internals/home-issues.md, "Before the first issue").
 */
final class RecentPosts
{
    /** @var list<StoryCandidates> */
    private readonly array $stories;

    public function __construct(
        TimelineStoryCandidates $timeline,
        DiaryStoryCandidates $diaries,
        TopicStoryCandidates $topics,
        EventStoryCandidates $events,
        private readonly TalkBurstCandidates $talk,
        private readonly ShowHomeIssue $show,
    ) {
        $this->stories = [$timeline, $diaries, $topics, $events];
    }

    public function __invoke(Member $viewer, CarbonImmutable $now): HydratedIssue
    {
        return $this->show->resolve($viewer, collect([
            ...$this->rows(HomeIssueSection::Stories, $this->newestStories($viewer)),
            ...$this->rows(HomeIssueSection::Talk, $this->talkedIn($now)),
        ]));
    }

    /** @return Collection<int, PlannedItem> */
    private function newestStories(Member $viewer): Collection
    {
        $section = HomeIssueSection::Stories;

        return collect($this->stories)
            ->filter(fn (StoryCandidates $kind): bool => $section->unit($kind->alias())?->enabled() ?? true)
            ->flatMap(fn (StoryCandidates $kind): Collection => $kind->recent($viewer, $section->cap()))
            ->sortByDesc(fn (PlannedItem $item): array => [$item->createdAt->getTimestamp(), $item->sourceId])
            ->take($section->cap());
    }

    /**
     * Over the stretch the first issue reaches back, but up to this moment.
     *
     * @return Collection<int, PlannedItem>
     */
    private function talkedIn(CarbonImmutable $now): Collection
    {
        $section = HomeIssueSection::Talk;

        return $section->unit($this->talk->alias())?->enabled() ?? true
            ? ($this->talk)(new HomeIssueWindow($now->subDays(PublishHomeIssue::FIRST_WINDOW_DAYS), $now), $section->cap())
            : collect();
    }

    /**
     * Ledger rows no one saves, so the gate and the page read these as they read an issue's.
     *
     * @param  Collection<int, PlannedItem>  $items
     * @return Collection<int, HomeIssueItem>
     */
    private function rows(HomeIssueSection $section, Collection $items): Collection
    {
        return $items->map(fn (PlannedItem $item): HomeIssueItem => new HomeIssueItem([
            'section' => $section,
            'source_type' => $item->sourceType,
            'source_id' => $item->sourceId,
            'stats' => $item->stats,
        ]));
    }
}
