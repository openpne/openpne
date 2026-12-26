<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Features\Block\BlockLookup;
use App\Features\Home\Data\HydratedItem;
use App\Features\Home\Data\SourceRef;
use App\Features\Home\HomeBlocks;
use App\Features\Home\HomeIssueSection;
use App\Features\Home\LookBackOmissions;
use App\Features\Home\Serializers\HomeIssueSerializer;
use App\Files\PostAttachments;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\HomeIssueItem;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\LookBackPosts;
use App\Support\ModernHome;
use App\Support\PreferenceKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A few posts of each month of a year, the same for every member (docs/internals/home-issues.md, "The year in review").
 *
 * @phpstan-type Choice array{months: array<int, list<string>>, counts: array{diaries: int, events: int, newMembers: int, newGroups: int}}
 */
final class YearReview
{
    /** The front page leads to the review from this day of the year. */
    private const OPENS = [12, 26];

    /** And until this day of January. */
    private const CLOSES = 7;

    private const SHOWN = 3;

    /** More than are shown, so that one left out for a reader has another in its place. */
    private const KEPT = 8;

    /** Fewer in the whole year make no review worth leading to. */
    private const FEWEST = 3;

    /** @var array<string, array{title: string, description: string|null, image: File|null}> */
    private array $quoted = [];

    /** @var list<StoryCandidates> */
    private readonly array $kinds;

    public function __construct(
        TimelineStoryCandidates $timeline,
        DiaryStoryCandidates $diaries,
        TopicStoryCandidates $topics,
        EventStoryCandidates $events,
        private readonly ShowHomeIssue $show,
    ) {
        $this->kinds = [$diaries, $events, $topics, $timeline];
    }

    /** @return array{year: int, href: string, images: list<array>}|null */
    public function invitation(Member $viewer, CarbonImmutable $now): ?array
    {
        $year = match (true) {
            $now->month === 1 && $now->day <= self::CLOSES => $now->year - 1,
            self::open($now->year, $now) => $now->year,
            default => null,
        };
        if ($year === null || ! (array_column(HomeBlocks::of(ModernHome::Issue), 'shown', 'id')['yearReview'] ?? true)) {
            return null;
        }

        $choice = $this->ready($year, $now);
        if ($choice === null) {
            return null;
        }
        if (array_sum(array_map('count', $choice['months'])) < self::FEWEST) {
            return null;
        }

        $items = $this->items($viewer, array_map(fn (array $refs): array => array_slice($refs, 0, 2), $choice['months']), 1);

        return $items === [] ? null : [
            'year' => $year,
            'href' => "/home/$year",
            'images' => array_values(array_filter(array_map(fn (array $month): ?array => HomeIssueSerializer::storyOf($month[0])['image'], $items))),
        ];
    }

    /** @return array{year: int, counts: array<string, int>, months: list<array{month: int, stories: list<array>}>}|null */
    public function page(Member $viewer, int $year, CarbonImmutable $now): ?array
    {
        if ($year >= $now->year && ! self::open($year, $now)) {
            return null;
        }

        $choice = $this->chosen($year, $now);
        $items = $this->items($viewer, $choice['months'], self::SHOWN);
        $months = [];
        foreach ($items as $month => $stories) {
            $stories = array_map(fn (HydratedItem $item): array => $this->story($viewer, $item), $stories);
            // The first in rank leads by its size; the reading order is the calendar's.
            $stories[0]['leads'] = true;
            usort($stories, fn (array $a, array $b): int => $a['day'] <=> $b['day']);
            $months[] = ['month' => $month, 'stories' => $stories];
        }

        return $months === [] ? null : ['year' => $year, 'counts' => $choice['counts'], 'months' => $months];
    }

    /**
     * What a link to the review says, `$month` 0 for the whole year; null where the page itself is not open.
     *
     * @return array{title: string, description: string|null, image: File|null}|null
     */
    public function quoted(Member $viewer, int $year, int $month, CarbonImmutable $now): ?array
    {
        if ($year >= $now->year && ! self::open($year, $now)) {
            return null;
        }

        // A page of a conversation can hold many links to the same year.
        return $this->quoted["{$viewer->getKey()}:$year:$month"] ??= (function () use ($viewer, $year, $month, $now): array {
            $months = $this->ready($year, $now)['months'] ?? [];
            $items = array_merge(...array_values($this->items(
                $viewer,
                $month === 0 ? array_map(fn (array $refs): array => array_slice($refs, 0, 1), $months) : array_intersect_key($months, [$month => true]),
                self::SHOWN,
            )));
            $pictures = array_filter(array_map(
                fn (HydratedItem $item): ?File => PostAttachments::partition($item->source->getRelationValue('images'))['images']->first()?->file,
                $items,
            ));

            return [
                'title' => $month === 0
                    ? __('Looking back on :year', ['year' => $year])
                    : __('Looking back on :month', ['month' => CarbonImmutable::create($year, $month)->locale(app()->getLocale())->isoFormat(app()->getLocale() === 'ja' ? 'YYYY年M月' : 'MMMM YYYY')]),
                'description' => $month === 0 || $items === [] ? null : implode(' / ', array_map(fn (HydratedItem $item): string => HomeIssueSerializer::storyOf($item)['headline'], $items)),
                'image' => array_first($pictures),
            ];
        })();
    }

    /**
     * The choice if it is made already. Else null, and it is made after the answer: a year of a large site takes seconds to go
     * through, which is not a page of something else to wait for. One reader at a time does the work.
     *
     * @return Choice|null
     */
    private function ready(int $year, CarbonImmutable $now): ?array
    {
        $choice = Cache::get(self::key($year, $now));
        if (! is_array($choice) && rescue(fn (): bool => Cache::add(self::key($year, $now).'.choosing', true, 60), false)) {
            defer(fn () => $this->chosen($year, $now));
        }

        return is_array($choice) ? $choice : null;
    }

    private static function open(int $year, CarbonImmutable $now): bool
    {
        return $year === $now->year && [$now->month, $now->day] >= self::OPENS;
    }

    private static function key(int $year, CarbonImmutable $now): string
    {
        // A year that is over has no more to choose from.
        return "home.year-review.$year".($year < $now->year ? '' : '.'.$now->toDateString());
    }

    /**
     * Made once a day, and once a month for a year that is over, so that everybody meets the same posts. Only which rows they
     * are is kept; whether each may be shown is asked at every reading.
     *
     * @return Choice
     */
    private function chosen(int $year, CarbonImmutable $now): array
    {
        $key = self::key($year, $now);
        $choice = Cache::get($key);
        if (! is_array($choice)) {
            $choice = $this->choose($year, $now);
            // A store that cannot be written costs the next reader a choice, not this one the page.
            rescue(fn () => Cache::put($key, $choice, $year < $now->year ? $now->addMonth() : $now->addDay()->startOfDay()));
        }

        return $choice;
    }

    /** @return Choice */
    private function choose(int $year, CarbonImmutable $now): array
    {
        $from = $now->setDate($year, 1, 1)->startOfDay();
        $until = $from->addYear()->min($now->addDay()->startOfDay());
        $kinds = array_filter($this->kinds, fn (StoryCandidates $kind): bool => HomeIssueSection::Stories->unit($kind->alias())?->enabled() ?? true);

        $months = [];
        for ($start = $from; $start < $until; $start = $start->addMonth()) {
            $rows = [];
            foreach ($kinds as $kind) {
                foreach ($this->bestOf($kind, $start, $start->addMonth()->min($until)) as $row) {
                    // A picture says the most at a glance. Answers alone would favour the saddest news a community has had.
                    $rows[] = [(int) $row->getAttribute('pictures_count') > 0, (int) $row->getAttribute('comments_count') + (int) $row->getAttribute('replies_count'), $row];
                }
            }
            usort($rows, fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

            // Everybody's first before anybody's second, so that a month is not one member's.
            $turn = [];
            $refs = [];
            foreach ($rows as $n => [, , $row]) {
                $author = (int) $row->getAttribute('member_id');
                $turn[$author] = ($turn[$author] ?? 0) + 1;
                $refs[] = [$turn[$author], $n, SourceRef::of($row)->key()];
            }
            sort($refs);
            if ($refs !== []) {
                $months[$start->month] = array_column(array_slice($refs, 0, self::KEPT), 2);
            }
        }

        [$diaries, $events] = $this->kinds;

        return ['months' => $months, 'counts' => [
            'diaries' => Feature::Diary->enabled() ? self::within($diaries->readableByEveryMember(), $from, $until)->toBase()->getCountForPagination() : 0,
            'events' => Feature::Group->enabled() ? self::within($events->readableByEveryMember(), $from, $until)->toBase()->getCountForPagination() : 0,
            'newMembers' => Member::query()->whereNull('owner_member_id')->where('created_at', '>=', $from)->where('created_at', '<', $until)->count(),
            'newGroups' => Feature::Group->enabled() ? Group::query()->where('created_at', '>=', $from)->where('created_at', '<', $until)->count() : 0,
        ]];
    }

    /** @return iterable<Model> */
    private function bestOf(StoryCandidates $kind, CarbonImmutable $from, CarbonImmutable $until): iterable
    {
        $query = $this->eligible($kind)->withCount('pictures');
        $model = $query->getModel();

        return self::within($query, $from, $until)
            ->orderByRaw('case when pictures_count > 0 then 1 else 0 end desc')
            ->orderByDesc($model instanceof TimelinePost ? 'replies_count' : 'comments_count')
            ->orderByDesc($model->qualifyColumn(self::dayColumn($model)))
            ->orderByDesc($model->getQualifiedKeyName())
            ->limit(self::KEPT)
            ->get();
    }

    /**
     * @param  Builder<covariant Model>  $query
     * @return Builder<covariant Model>
     */
    private static function within(Builder $query, CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        $model = $query->getModel();
        $column = $model->qualifyColumn(self::dayColumn($model));

        return $model instanceof GroupEvent
            ? $query->where($column, '>=', $from->toDateString())->where($column, '<', $until->toDateString())
            : $query->where($column, '>=', $from)->where($column, '<', $until);
    }

    /**
     * What may be in a review at all, whoever reads: open to every member as a story of an issue is, and its author still here,
     * a person, able to sign in, and not unwilling.
     *
     * @return Builder<covariant Model>
     */
    private function eligible(StoryCandidates $kind): Builder
    {
        $query = $kind->readableByEveryMember();
        $model = $query->getModel();
        $author = $model->qualifyColumn('member_id');

        $query->whereExists(DB::table('members')
            ->whereColumn('members.id', $author)
            ->where('members.is_login_rejected', false)
            ->whereNull('members.withdrawal_started_at')
            ->whereNull('members.owner_member_id'));
        $query->whereNotExists(DB::table('member_preferences')
            ->whereColumn('member_preferences.member_id', $author)
            ->where('member_preferences.key', PreferenceKey::LookBack->value)
            ->where('member_preferences.value', LookBackPosts::LeftOut->value));
        LookBackOmissions::exclude($query->getQuery(), $kind->alias(), $model->getQualifiedKeyName());

        // A line in passing that nobody answered is not worth coming back.
        if ($model instanceof TimelinePost) {
            $query->where(fn (Builder $q) => $q->whereHas('pictures')->orWhereHas('replies'));
        }

        return $query;
    }

    /**
     * The posts as $viewer may read them, a month without any left out.
     *
     * @param  array<int, list<string>>  $months
     * @return array<int, list<HydratedItem>>
     */
    private function items(Member $viewer, array $months, int $shown): array
    {
        $ids = [];
        foreach (array_merge(...array_values($months)) as $ref) {
            [$type, $id] = explode(':', $ref);
            $ids[$type][] = (int) $id;
        }
        $still = [];
        foreach ($this->kinds as $kind) {
            foreach (isset($ids[$kind->alias()]) ? $this->eligible($kind)->whereKey($ids[$kind->alias()])->pluck($this->eligible($kind)->getModel()->getQualifiedKeyName()) : [] as $id) {
                $still[$kind->alias().':'.$id] = true;
            }
        }

        $hydrated = $this->show->resolve($viewer, collect(array_keys($still))->map(function (string $ref): HomeIssueItem {
            [$type, $id] = explode(':', $ref);

            return new HomeIssueItem(['section' => HomeIssueSection::Stories, 'source_type' => $type, 'source_id' => (int) $id]);
        }))->items(HomeIssueSection::Stories);

        // Either way round, and on a board too: nobody is reminded of a person one of the two has blocked.
        $blocked = array_flip(array_map(intval(...), BlockLookup::idsBlockedBetween($viewer)));
        $items = [];
        foreach ($hydrated as $item) {
            if (! isset($blocked[(int) $item->source->getAttribute('member_id')])) {
                $items[SourceRef::of($item->source)->key()] = $item;
            }
        }

        $told = [];
        foreach ($months as $month => $refs) {
            $stories = [];
            foreach ($refs as $ref) {
                if (isset($items[$ref]) && count($stories) < $shown) {
                    $stories[] = $items[$ref];
                }
            }
            if ($stories !== []) {
                $told[$month] = $stories;
            }
        }

        return $told;
    }

    private function story(Member $viewer, HydratedItem $item): array
    {
        $source = $item->source;

        return [
            ...HomeIssueSerializer::storyOf($item),
            'day' => CarbonImmutable::parse($source->getAttribute(self::dayColumn($source)))->toDateString(),
            'source' => $source->getMorphClass(),
            'leads' => false,
            'mayOmit' => LookBackOmissions::mayOmit($viewer, $source),
        ];
    }

    /** An event is told on the day it was held, not the day it was announced. */
    private static function dayColumn(Model $source): string
    {
        return $source instanceof GroupEvent ? 'open_date' : 'created_at';
    }
}
