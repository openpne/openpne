<?php

declare(strict_types=1);

namespace App\Features\Home\Serializers;

use App\Features\Diary\DiaryTitle;
use App\Features\Diary\Serializers\DiarySerializer;
use App\Features\GroupEvent\Serializers\GroupEventSerializer;
use App\Features\GroupTopic\Serializers\GroupTopicSerializer;
use App\Features\Home\Data\HomeIssueDay;
use App\Features\Home\Data\HomeIssueMonth;
use App\Features\Home\Data\HomeIssueSummary;
use App\Features\Home\Data\HomeIssueWindow;
use App\Features\Home\Data\HydratedIssue;
use App\Features\Home\Data\HydratedItem;
use App\Features\Home\Data\OnThisDayStory;
use App\Features\Home\Data\TalkStretch;
use App\Features\Home\HomeIssueSection;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Timeline\Serializers\TimelinePostSerializer;
use App\Files\FileOwners;
use App\Files\PostAttachments;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\HomeIssue;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use App\Support\ChatPreview;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The issue page's payload: a story travels as a headline, a dek and a picture — never a body, no
 * rendered HTML, no link card, no entity ranges — and every optional key is absent when its section
 * is empty rather than `[]` (docs/internals/home-issues.md, "Rendering"). What is there is what
 * survived the gate, not what was published.
 */
final class HomeIssueSerializer
{
    /**
     * How much of a body a dek carries, as a display width (a fullwidth glyph spends two of it).
     * Wider than the feed's row-height cut: a dek is two or three lines of a card, not one line of
     * a list, and it is the only thing on the page saying what a story is about.
     */
    private const DEK_WIDTH = 180;

    /**
     * @return array{issue: array|null, prev: array|null, next: array|null}
     */
    public static function page(
        ?HomeIssue $issue,
        ?HydratedIssue $hydrated,
        ?HomeIssue $previous,
        ?HomeIssue $next,
        CarbonImmutable $now,
    ): array {
        return [
            'issue' => $issue === null || $hydrated === null ? null : self::issue($issue, $hydrated, $now),
            'prev' => self::ref($previous),
            'next' => self::ref($next),
        ];
    }

    /**
     * Null-transparent, so a caller can forward a missing neighbour straight through.
     *
     * @return array{date: string, number: int, href: string}|null
     */
    public static function ref(?HomeIssue $issue): ?array
    {
        return $issue === null ? null : self::linkTo($issue);
    }

    /**
     * @param  Collection<int, HomeIssue>  $issues
     * @return list<array{date: string, number: int, href: string}>
     */
    public static function refs(Collection $issues): array
    {
        return $issues->map(fn (HomeIssue $issue): array => self::linkTo($issue))->values()->all();
    }

    /**
     * A null month is a site that has published nothing, which has no month to be in.
     *
     * @param  Collection<int, HomeIssue>  $issues  newest first
     * @param  array<int, HomeIssueSummary>  $summaries  keyed by issue id
     * @param  list<array{year: int, month: int, count: int, href: string}>  $months  every month that holds an issue
     * @return array{month: array|null, prev: array|null, next: array|null, days: list<array>, months: list<array>}
     */
    public static function month(
        ?HomeIssueMonth $month,
        Collection $issues,
        array $summaries,
        ?HomeIssueMonth $previous,
        ?HomeIssueMonth $next,
        array $months,
    ): array {
        return [
            'month' => self::monthRef($month),
            'prev' => self::monthRef($previous),
            'next' => self::monthRef($next),
            'days' => $issues
                ->map(fn (HomeIssue $issue): array => self::day($issue, $summaries[(int) $issue->getKey()] ?? new HomeIssueSummary))
                ->values()
                ->all(),
            'months' => $months,
        ];
    }

    /** @return array{year: int, month: int, href: string}|null */
    private static function monthRef(?HomeIssueMonth $month): ?array
    {
        return $month === null ? null : ['year' => $month->year, 'month' => $month->month, 'href' => $month->href()];
    }

    /** Every list is present and may be empty: a day with nothing left is its date alone. */
    private static function day(HomeIssue $issue, HomeIssueSummary $summary): array
    {
        return [
            ...self::linkTo($issue),
            'bornDays' => self::bornDaysOf(self::summaryBornOf($summary), self::windowOf($issue)),
            'items' => array_map(self::item(...), $summary->items()),
            'more' => $summary->more(),
            'newcomers' => array_map(fn (Member $member): array => [
                ...MemberRefSerializer::ref($member),
                'href' => "/member/{$member->getKey()}",
            ], $summary->newcomers),
            'newGroups' => array_map(fn (Group $group): array => [
                ...self::scope($group),
                'href' => "/groups/{$group->getKey()}",
            ], $summary->newGroups),
        ];
    }

    private static function item(Diary|TimelinePost|GroupTopic|GroupEvent|TalkStretch $item): array
    {
        if ($item instanceof TalkStretch) {
            $author = $item->last->author;

            return [
                'kind' => 'talk',
                'href' => "/groups/{$item->group->getKey()}/talk?m={$item->last->getKey()}",
                'group' => self::scope($item->group),
                'speaker' => $author === null ? null : MemberRefSerializer::ref($author),
                // The picture that came through the gate, never the row's own word that it has one.
                'line' => ChatPreview::lineOrImages([(string) $item->last->body], $item->picture !== null),
                'count' => $item->count,
                'image' => $item->picture,
            ];
        }

        return [
            'kind' => self::kindOf($item),
            'href' => self::hrefOf($item),
            'headline' => self::headline($item),
            'responses' => self::countOf($item, $item instanceof TimelinePost ? 'replies' : 'comments'),
            'groupName' => $item instanceof GroupTopic || $item instanceof GroupEvent ? (string) $item->group->name : null,
        ];
    }

    private static function kindOf(Diary|TimelinePost|GroupTopic|GroupEvent $source): string
    {
        return match (true) {
            $source instanceof Diary => 'diary',
            $source instanceof TimelinePost => 'timeline',
            $source instanceof GroupTopic => 'topic',
            $source instanceof GroupEvent => 'event',
        };
    }

    private static function hrefOf(Diary|TimelinePost|GroupTopic|GroupEvent $source): string
    {
        return match (true) {
            $source instanceof Diary => "/diary/{$source->getKey()}",
            $source instanceof TimelinePost => "/timeline/{$source->getKey()}",
            $source instanceof GroupTopic => "/topics/{$source->getKey()}",
            $source instanceof GroupEvent => "/events/{$source->getKey()}",
        };
    }

    /** @return array{date: string, number: int, href: string} */
    private static function linkTo(HomeIssue $issue): array
    {
        $date = CarbonImmutable::parse($issue->issue_date);

        return [
            // A civil date, never an instant: the day an issue covers has no time in it, and an ISO
            // midnight would land a day west of UTC in the reader's browser.
            'date' => $date->format('Y-m-d'),
            'number' => (int) $issue->number,
            'href' => '/home/'.$date->format('Y/m/d'),
        ];
    }

    private static function windowOf(HomeIssue $issue): HomeIssueWindow
    {
        return new HomeIssueWindow(
            CarbonImmutable::parse($issue->window_start),
            CarbonImmutable::parse($issue->published_at),
        );
    }

    /**
     * Which days an issue is ABOUT, which is not the same as its stretch: a day of happenings runs
     * 06:00 to 06:00 (HomeIssueDay).
     *
     * @return array{from: string, to: string}
     */
    private static function daysOf(HomeIssueWindow $window): array
    {
        return [
            'from' => $window->firstDay()->format('Y-m-d'),
            'to' => $window->lastDay()->format('Y-m-d'),
        ];
    }

    /**
     * The days what this reader is shown was born on, so a gap of quiet days does not widen the band
     * and a row the gate withheld does not either; the window's days when nothing survived
     * (docs/internals/home-issues.md, "A day runs 06:00 → 06:00").
     *
     * @param  list<CarbonImmutable>  $born
     * @return array{from: string, to: string}
     */
    private static function bornDaysOf(array $born, HomeIssueWindow $window): array
    {
        if ($born === []) {
            return self::daysOf($window);
        }

        $first = $window->firstDay()->format('Y-m-d');
        $last = $window->lastDay()->format('Y-m-d');
        // One second back, as the window's own last day is read: a row on the closing boundary
        // belongs to the issue that closed on it.
        $days = array_map(
            fn (CarbonImmutable $instant): string => min(max(HomeIssueDay::of($instant->subSecond())->format('Y-m-d'), $first), $last),
            $born,
        );

        return ['from' => min($days), 'to' => max($days)];
    }

    /** @return list<CarbonImmutable> */
    private static function bornOf(HydratedIssue $hydrated): array
    {
        $zone = (string) config('app.timezone');
        $born = [];

        foreach ([HomeIssueSection::Stories, HomeIssueSection::Newcomers, HomeIssueSection::NewGroups] as $section) {
            foreach ($hydrated->items($section) as $item) {
                if ($item->source->created_at !== null) {
                    $born[] = CarbonImmutable::instance($item->source->created_at);
                }
            }
        }

        foreach ($hydrated->items(HomeIssueSection::Talk) as $item) {
            foreach ($item->extra['messages'] as $message) {
                // Back into the site's zone: a parsed offset is a fixed one, and its midnight drifts
                // from the site's across a DST change.
                $born[] = CarbonImmutable::parse($message['createdAt'])->setTimezone($zone);
            }
        }

        return $born;
    }

    /**
     * A month reads an issue shallower than its page does, a room by its last message alone, so a
     * stretch of days can be named narrower here than on the day's own page.
     *
     * @return list<CarbonImmutable>
     */
    private static function summaryBornOf(HomeIssueSummary $summary): array
    {
        $born = [];

        foreach ([...$summary->stories, ...$summary->newcomers, ...$summary->newGroups] as $source) {
            if ($source->created_at !== null) {
                $born[] = CarbonImmutable::instance($source->created_at);
            }
        }

        foreach ($summary->bursts as $stretch) {
            if ($stretch->last->created_at !== null) {
                $born[] = CarbonImmutable::instance($stretch->last->created_at);
            }
        }

        return $born;
    }

    private static function issue(HomeIssue $issue, HydratedIssue $hydrated, CarbonImmutable $now): array
    {
        $window = self::windowOf($issue);

        return [
            ...self::linkTo($issue),
            'monthHref' => HomeIssueMonth::of(CarbonImmutable::parse($issue->issue_date))->href(),
            // The band names the days what is shown was born on; the colophon the window's instants.
            'bornDays' => self::bornDaysOf(self::bornOf($hydrated), $window),
            'window' => [
                'from' => $window->start->toIso8601String(),
                'to' => $window->end->toIso8601String(),
            ],
            // Whether the page is showing what there is, not whether it is dated today: a fresh
            // front page covers the day before, and the calendar would call it stale.
            'isCurrent' => CarbonImmutable::parse($issue->issue_date)->startOfDay()
                ->greaterThanOrEqualTo(HomeIssueDay::latest($now)),
            ...self::posts($hydrated),
            ...self::section('newcomers', $hydrated->items(HomeIssueSection::Newcomers),
                fn (array $items): array => PageSections::people(self::sourcesOf($items))),
            ...self::section('newGroups', $hydrated->items(HomeIssueSection::NewGroups),
                fn (array $items): array => PageSections::groups(self::sourcesOf($items))),
            ...self::section('upcomingEvents', $hydrated->items(HomeIssueSection::UpcomingEvents),
                self::calendar(...)),
        ];
    }

    /**
     * What members wrote: the two bands an issue shares with the front page before the first one.
     *
     * @return array{stories?: list<array>, talkBursts?: list<array>}
     */
    public static function posts(HydratedIssue $hydrated): array
    {
        return [
            ...self::section('stories', $hydrated->items(HomeIssueSection::Stories),
                fn (array $items): array => array_map(self::story(...), $items)),
            ...self::section('talkBursts', $hydrated->items(HomeIssueSection::Talk),
                fn (array $items): array => array_map(self::burst(...), $items)),
        ];
    }

    /**
     * `today` is the site's day it was chosen for, `day` the one it is of.
     *
     * @return array{today: string, day: string, years: int, story: array, source: string, mayOmit: bool}|null
     */
    public static function onThisDay(?OnThisDayStory $story, CarbonImmutable $now): ?array
    {
        return $story === null ? null : [
            'today' => $now->toDateString(),
            'day' => $story->day->toDateString(),
            'years' => $story->years,
            'story' => self::story($story->item),
            'source' => $story->item->source->getMorphClass(),
            'mayOmit' => $story->mayOmit,
        ];
    }

    private static function story(HydratedItem $hydrated): array
    {
        $source = $hydrated->source;

        return match (true) {
            $source instanceof Diary => self::card(
                $source,
                DiaryTitle::own($source) === '' ? '' : self::dek($source->body, $source->format),
                null,
                self::countOf($source, 'comments'),
            ),
            $source instanceof TimelinePost => self::card(
                $source,
                self::postLines($source)[1],
                null,
                self::countOf($source, 'replies'),
            ),
            $source instanceof GroupTopic => self::card(
                $source,
                self::dek($source->body, $source->format),
                self::scope($source->group),
                self::countOf($source, 'comments'),
            ),
            $source instanceof GroupEvent => self::card(
                $source,
                self::dek($source->body, $source->format),
                self::scope($source->group),
                self::countOf($source, 'comments'),
            ),
        };
    }

    private static function headline(Diary|TimelinePost|GroupTopic|GroupEvent $source): string
    {
        return match (true) {
            $source instanceof Diary => DiaryTitle::label($source),
            $source instanceof TimelinePost => self::postLines($source)[0],
            default => (string) $source->name,
        };
    }

    /**
     * A post has no title, so its opening line stands in for one and the dek is what is left after
     * it. A post opening on a blank line is headlined by its words instead, since the block is one
     * link that cannot be named by nothing.
     *
     * @return array{string, string} the headline, then the dek
     */
    private static function postLines(TimelinePost $post): array
    {
        $lead = Str::trim(self::firstLine($post->body));
        $rest = self::dek(self::afterFirstLine($post->body), BodyFormat::Plain);

        return $lead === '' ? [$rest, ''] : [$lead, $rest];
    }

    private static function pictureOf(Diary|TimelinePost|GroupTopic|GroupEvent $source): ?array
    {
        return self::picture(PostAttachments::partition($source->images)['images'], match (true) {
            $source instanceof Diary => DiarySerializer::image(...),
            $source instanceof TimelinePost => TimelinePostSerializer::image(...),
            $source instanceof GroupTopic => GroupTopicSerializer::image(...),
            $source instanceof GroupEvent => GroupEventSerializer::image(...),
        });
    }

    /**
     * The fields every story has, whatever it is. `kind` names the story in its mark, not a
     * shape switch: one shape, and what a kind does not have is null rather than a key the page has
     * to ask about — a diary has no group the way a story with no photograph has no picture.
     */
    private static function card(
        Diary|TimelinePost|GroupTopic|GroupEvent $source,
        string $dek,
        ?array $group,
        int $commentCount,
    ): array {
        return [
            'kind' => self::kindOf($source),
            'id' => (int) $source->getKey(),
            'href' => self::hrefOf($source),
            'headline' => self::headline($source),
            'dek' => $dek,
            'author' => $source->member === null ? null : MemberRefSerializer::ref($source->member),
            'group' => $group,
            'createdAt' => $source->created_at->toIso8601String(),
            'commentCount' => $commentCount,
            'image' => self::pictureOf($source),
        ];
    }

    private static function dek(?string $body, BodyFormat $format): string
    {
        return BodyRenderer::excerpt($body, $format, self::DEK_WIDTH);
    }

    /**
     * The one picture a block draws: the first posted with the story, in the shape every grid
     * picture travels in. A row whose file is gone is skipped rather than drawn as an empty box.
     *
     * @param  Collection<int, Model>  $images
     * @param  callable(Model): array  $shape
     */
    private static function picture(Collection $images, callable $shape): ?array
    {
        $first = $images->first(fn (Model $image): bool => $image->file !== null);

        return $first === null ? null : $shape($first);
    }

    /** A count the eager load already made, or one this call asks for rather than reporting zero. */
    private static function countOf(Model $source, string $relation): int
    {
        $key = "{$relation}_count";

        return (int) ($source->{$key} ?? $source->loadCount($relation)->{$key});
    }

    /**
     * Nothing here comes from the row's frozen stats — those record why it was chosen, and are never
     * re-read as current truth (docs/internals/home-issues.md, "Frozen stats are provenance").
     */
    private static function burst(HydratedItem $hydrated): array
    {
        /** @var Group $group */
        $group = $hydrated->source;
        $burst = $hydrated->extra;

        return [
            'group' => self::scope($group),
            'count' => $burst['count'],
            'messages' => $burst['messages'],
            'href' => $burst['href'],
        ];
    }

    /**
     * Soonest first by what the events say now: a day or a time changed since publishing moves the row,
     * as the row shows the new one. The order is UpcomingEventCandidates'.
     *
     * @param  list<HydratedItem>  $items
     * @return list<array>
     */
    private static function calendar(array $items): array
    {
        return self::sourcesOf($items)
            ->sortBy(fn (GroupEvent $event): array => [
                $event->open_date->getTimestamp(),
                $event->open_time ?? '',
                $event->id,
            ])
            ->map(HomeSerializer::activityEntry(...))
            ->values()
            ->all();
    }

    /**
     * A section key, present only when the section has something in it.
     *
     * @param  list<HydratedItem>  $items
     * @param  callable(list<HydratedItem>): list<array>  $shape
     */
    private static function section(string $key, array $items, callable $shape): array
    {
        return $items === [] ? [] : [$key => $shape($items)];
    }

    /**
     * @param  list<HydratedItem>  $items
     * @return Collection<int, Model>
     */
    private static function sourcesOf(array $items): Collection
    {
        return collect($items)->map(fn (HydratedItem $item): Model => $item->source);
    }

    /**
     * The group a board entry or a burst belongs to, as much of it as a byline draws — the avatar
     * size the activity row's byline uses, not the larger tile a group grid serves.
     *
     * @return array{id: int, name: string, imageUrl: string|null}
     */
    private static function scope(Group $group): array
    {
        // The row in hand is the one FilePolicy would otherwise read again to sign the image's URL.
        if ($group->image !== null) {
            app(FileOwners::class)->note($group);
        }

        return [
            'id' => (int) $group->getKey(),
            'name' => $group->name,
            'imageUrl' => $group->image?->thumbnailUrl(120, 120, square: true),
        ];
    }

    /** A body's first line, counted in code points so no astral character is cut in half. */
    private static function firstLine(?string $body): string
    {
        $break = mb_strpos((string) $body, "\n");

        return $break === false ? (string) $body : mb_substr((string) $body, 0, $break);
    }

    /** The same body with that line taken off; empty when there was no break to take it at. */
    private static function afterFirstLine(?string $body): string
    {
        $break = mb_strpos((string) $body, "\n");

        return $break === false ? '' : mb_substr((string) $body, $break + 1);
    }
}
