<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Features\GroupTalk\Queries\TalkSampleDigest;
use App\Features\Home\Data\HydratedIssue;
use App\Features\Home\Data\HydratedItem;
use App\Features\Home\HomeIssueSection;
use App\Features\Home\HomeItemGate;
use App\Models\HomeIssue;
use App\Models\HomeIssueItem;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * An issue read by one member: its ledger resolved back through every source's own gate. The reads
 * are bounded — one per source table, and the relations the gate asks about in one query each
 * ({@see ViewerRelations}) — with talk the exception, whose stretch is read room by room.
 */
final class ShowHomeIssue
{
    public function __construct(
        private readonly HomeItemGate $gate,
        private readonly HomeIssueSources $sources,
        private readonly TalkSampleDigest $talk,
    ) {}

    public function __invoke(Member $viewer, HomeIssue $issue): HydratedIssue
    {
        /** @var EloquentCollection<int, HomeIssueItem> $items ordered by section, then rank */
        $items = $issue->items()->get();

        return $this->resolve($viewer, $items);
    }

    /**
     * Rows that need not be stored: the front page asks the same of what it lists before any issue
     * ({@see RecentPosts}).
     *
     * @param  Collection<int, HomeIssueItem>  $items  in the order each section is drawn
     */
    public function resolve(Member $viewer, Collection $items): HydratedIssue
    {
        $sources = $this->sources->forPage($items);
        $this->sources->warmRelations($viewer, $sources);

        $admitted = $items->filter(fn (HomeIssueItem $item): bool => $this->gate->admits($viewer, $item, $this->sourceOf($item, $sources)));
        $bursts = $this->bursts($viewer, $admitted->filter(fn (HomeIssueItem $item): bool => $item->section === HomeIssueSection::Talk), $sources);

        $sections = [];

        foreach ($admitted as $key => $item) {
            if ($item->section === HomeIssueSection::Talk && ! isset($bursts[$key])) {
                continue;
            }

            $sections[$item->section->value][] = new HydratedItem($item, $this->sourceOf($item, $sources), $bursts[$key] ?? []);
        }

        return new HydratedIssue($sections);
    }

    /**
     * The row stores no message, so one deleted since is simply not there rather than a hole, and a stretch with
     * nothing left has nothing to report.
     *
     * @param  Collection<int, HomeIssueItem>  $items  admitted, so each names a room that is open and a window
     * @param  array<string, Collection<int, Model>>  $sources
     * @return array<int, array{count: int, href: string, messages: list<array<string, mixed>>}> by the key of the item
     */
    private function bursts(Member $viewer, Collection $items, array $sources): array
    {
        $tails = $this->talk->tails($items->map(fn (HomeIssueItem $item): array => [$this->sourceOf($item, $sources), ...$this->gate->window($item)])->all());

        return array_map(fn (array $tail): array => [
            'count' => $tail['count'],
            // The way in is the first surviving message rather than the instant the window opens on:
            // an issue pointing at an hour whose messages have all gone would land the reader in a
            // stretch nobody can read.
            'href' => "/groups/{$tail['first']->group_id}/talk?m={$tail['first']->getKey()}",
            // The END of the stretch: an excerpt is read as where the conversation got to, and the
            // first issue ever reaches back a week, whose opening lines describe a room that has
            // since moved on.
            'messages' => $this->talk->excerpt($viewer, $tail['messages']),
        ], $tails);
    }

    /** @param  array<string, Collection<int, Model>>  $sources */
    private function sourceOf(HomeIssueItem $item, array $sources): ?Model
    {
        return $sources[(string) $item->source_type][(int) $item->source_id] ?? null;
    }
}
