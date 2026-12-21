<?php

declare(strict_types=1);

namespace App\Features\Home\Actions;

use App\Features\Home\Data\HomeIssueDay;
use App\Features\Home\Data\HomeIssuePlan;
use App\Features\Home\Data\HomeIssueWindow;
use App\Features\Home\Data\PlannedItem;
use App\Features\Home\Data\SourceRef;
use App\Features\Home\HomeIssueSection;
use App\Features\Home\Queries\DiaryStoryCandidates;
use App\Features\Home\Queries\EventStoryCandidates;
use App\Features\Home\Queries\LatestHomeIssue;
use App\Features\Home\Queries\NewcomerCandidates;
use App\Features\Home\Queries\NewGroupCandidates;
use App\Features\Home\Queries\StoryCandidates;
use App\Features\Home\Queries\TalkBurstCandidates;
use App\Features\Home\Queries\TimelineStoryCandidates;
use App\Features\Home\Queries\TopicStoryCandidates;
use App\Features\Home\Queries\UpcomingEventCandidates;
use App\Models\HomeIssue;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * {@see plan()} decides and writes nothing, so a dry run and a publish reach their answer down the
 * same path; {@see __invoke()} commits that decision in one transaction. An issue is dated by the
 * last day its window covers ({@see HomeIssueDay}), never by the day it is built on
 * (docs/internals/home-issues.md, "A day runs 06:00 → 06:00").
 */
final class PublishHomeIssue
{
    /** Site-clock time of day an issue goes out. */
    public const TIME = '06:00';

    /** How far the very first issue reaches back: there is no previous `published_at` to start from. */
    public const FIRST_WINDOW_DAYS = 7;

    public function __construct(
        private readonly LatestHomeIssue $latestIssue,
        private readonly TimelineStoryCandidates $timelineStories,
        private readonly DiaryStoryCandidates $diaryStories,
        private readonly TopicStoryCandidates $topicStories,
        private readonly EventStoryCandidates $eventStories,
        private readonly TalkBurstCandidates $talkBursts,
        private readonly NewcomerCandidates $newcomers,
        private readonly NewGroupCandidates $newGroups,
        private readonly UpcomingEventCandidates $upcomingEvents,
    ) {}

    /**
     * Meant to run as the top-level transaction: nested inside another, the framework answers a
     * concurrency error with a DeadlockException the catch below does not see. `$window` is a
     * backfilled day's own stretch (docs/internals/home-issues.md, "Schedule and idempotency") and
     * `$pin` an operator's lead, dropped rather than thrown on when it fails eligibility.
     */
    public function __invoke(CarbonImmutable $now, ?SourceRef $pin = null, ?HomeIssueWindow $window = null): ?HomeIssue
    {
        $given = $window;

        try {
            // Retried for MySQL, where two runs can deadlock on the locking read.
            return DB::transaction(function () use ($now, $pin, $given): ?HomeIssue {
                // Planned under the number lock, so a run that waited on another writer of the archive
                // plans over what that writer committed (docs/internals/home-issues.md, "Schedule and idempotency").
                $number = $this->nextNumber();
                $window = $given ?? $this->window($now);

                $existing = $this->publishedOn($window->lastDay());
                if ($existing !== null) {
                    return $existing;
                }

                $plan = $this->plan($now, $pin, $window);

                return $plan === null ? null : $this->write($plan, $number);
            }, attempts: 3);
        } catch (QueryException $e) {
            // A run that failed while another published the day reports what the other wrote; a
            // failure with no issue to report stays loud.
            return $this->publishedOn(($given ?? $this->window($now))->lastDay()) ?? throw $e;
        }
    }

    /**
     * $day is the day an issue is dated by ({@see HomeIssueWindow::lastDay()}), not the day a run
     * happens on. `whereDate` rather than an equality: MySQL truncates Eloquent's cast date into its
     * DATE column and SQLite keeps it whole, so a literal matching one would miss the other.
     */
    public function publishedOn(CarbonImmutable $day): ?HomeIssue
    {
        return HomeIssue::query()->whereDate('issue_date', $day->toDateString())->first();
    }

    /**
     * Null is the quiet-day rule ({@see HomeIssuePlan::isBlank()}): a day on which nothing was born gets no
     * issue rather than an empty one.
     */
    public function plan(CarbonImmutable $now, ?SourceRef $pin = null, ?HomeIssueWindow $window = null): ?HomeIssuePlan
    {
        $window ??= $this->window($now);

        $stories = $this->stories($window);
        $lead = $pin === null ? null : $this->lead($pin);

        if ($lead !== null) {
            // Dropping the duplicate is what keeps the (issue, section, source, id) unique out of
            // this: an operator pinning the item the algorithm already chose is the ordinary case,
            // not a mistake.
            $stories = array_values(array_filter(
                $stories,
                fn (PlannedItem $item): bool => $item->ref()->key() !== $lead->ref()->key(),
            ));
            array_unshift($stories, $lead);
            $stories = array_slice($stories, 0, HomeIssueSection::Stories->cap());
        }

        $plan = new HomeIssuePlan(
            $window->lastDay()->toDateString(),
            $window,
            [
                HomeIssueSection::Stories->value => $stories,
                HomeIssueSection::Talk->value => $this->section(
                    HomeIssueSection::Talk,
                    $this->talkBursts->alias(),
                    fn (int $limit): array => ($this->talkBursts)($window, $limit)->all(),
                ),
                HomeIssueSection::Newcomers->value => $this->section(
                    HomeIssueSection::Newcomers,
                    $this->newcomers->alias(),
                    fn (int $limit): array => ($this->newcomers)($window, $limit)->all(),
                ),
                HomeIssueSection::NewGroups->value => $this->section(
                    HomeIssueSection::NewGroups,
                    $this->newGroups->alias(),
                    fn (int $limit): array => ($this->newGroups)($window, $limit)->all(),
                ),
                HomeIssueSection::UpcomingEvents->value => $this->section(
                    HomeIssueSection::UpcomingEvents,
                    $this->upcomingEvents->alias(),
                    fn (int $limit): array => ($this->upcomingEvents)($now, $limit)->all(),
                ),
            ],
            $pin !== null && $lead === null ? $pin : null,
        );

        return $plan->isBlank() ? null : $plan;
    }

    /**
     * The previous issue's `published_at` (exclusive) to the last 06:00 boundary at or before now
     * (inclusive), so an issue that ran late still covers exactly what the one before it did not.
     * Closed on the boundary and never on the clock, which is why a run by hand publishes what the
     * schedule would have (docs/internals/home-issues.md, "A day runs 06:00 → 06:00").
     */
    public function window(CarbonImmutable $now): HomeIssueWindow
    {
        $previous = ($this->latestIssue)();
        $end = HomeIssueDay::window(HomeIssueDay::latest($now))->end;

        return new HomeIssueWindow(
            $previous === null ? $end->subDays(self::FIRST_WINDOW_DAYS) : CarbonImmutable::parse($previous->published_at),
            $end,
        );
    }

    /**
     * MySQL holds the locking read to the end of the enclosing transaction, and SQLite compiles the
     * clause away and serializes writers when their transaction begins. Called outside a transaction it
     * is a prediction, which is all a dry run needs.
     */
    public function nextNumber(): int
    {
        return (int) HomeIssue::query()->lockForUpdate()->max('number') + 1;
    }

    /**
     * Each kind is asked for the whole cap so the merged top-N is exact — asking for a share each
     * would cap a quiet kind's best story out for a busier kind's eighth.
     *
     * @return list<PlannedItem>
     */
    private function stories(HomeIssueWindow $window): array
    {
        $cap = HomeIssueSection::Stories->cap();
        $items = [];

        foreach ($this->storyQueries() as $query) {
            if (! $this->unitOn(HomeIssueSection::Stories, $query->alias())) {
                continue;
            }

            foreach ($query($window, $cap) as $item) {
                $items[] = $item;
            }
        }

        // Sorting is stable in PHP, so equal-in-every-key items keep the order the kinds were walked
        // in rather than an arbitrary one.
        usort($items, fn (PlannedItem $a, PlannedItem $b): int => [
            $b->score, $b->createdAt->getTimestamp(), $b->sourceId,
        ] <=> [
            $a->score, $a->createdAt->getTimestamp(), $a->sourceId,
        ]);

        return array_slice($items, 0, $cap);
    }

    /**
     * A single-source section, or nothing at all when its unit is switched off — the query is not
     * run rather than run and discarded.
     *
     * @param  callable(int): list<PlannedItem>  $candidates
     * @return list<PlannedItem>
     */
    private function section(HomeIssueSection $section, string $alias, callable $candidates): array
    {
        return $this->unitOn($section, $alias) ? $candidates($section->cap()) : [];
    }

    /** The pinned story, or null if it is not one this issue may carry. */
    private function lead(SourceRef $pin): ?PlannedItem
    {
        if (! HomeIssueSection::Stories->allowsSource($pin->type) || ! $this->unitOn(HomeIssueSection::Stories, $pin->type)) {
            return null;
        }

        foreach ($this->storyQueries() as $query) {
            if ($query->alias() === $pin->type) {
                return $query->find($pin->id);
            }
        }

        return null;
    }

    private function unitOn(HomeIssueSection $section, string $alias): bool
    {
        $unit = $section->unit($alias);

        return $unit === null || $unit->enabled();
    }

    /** @return list<StoryCandidates> */
    private function storyQueries(): array
    {
        return [$this->timelineStories, $this->diaryStories, $this->topicStories, $this->eventStories];
    }

    /** The issue and its ledger, in one transaction — an issue with half a ledger is not an issue. */
    private function write(HomeIssuePlan $plan, int $number): HomeIssue
    {
        $issue = HomeIssue::create([
            'number' => $number,
            'issue_date' => $plan->issueDate,
            'window_start' => $plan->window->start,
            'published_at' => $plan->window->end,
        ]);

        foreach (HomeIssueSection::cases() as $section) {
            $rank = 0;

            foreach ($plan->items($section) as $item) {
                $issue->items()->create([
                    'section' => $section,
                    'rank' => ++$rank,
                    'source_type' => $item->sourceType,
                    'source_id' => $item->sourceId,
                    'score' => $item->score,
                    'stats' => $item->stats,
                ]);
            }
        }

        return $issue;
    }
}
