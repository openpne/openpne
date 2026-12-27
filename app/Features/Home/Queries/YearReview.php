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
use App\Models\Diary;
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
use App\Support\SurfaceResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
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
    private const KEPT = 12;

    /** Fewer in the whole year make no review worth leading to. */
    private const FEWEST = 3;

    /** @var array<string, array<int, list<HydratedItem>>> */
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

    /** Whether the site has it at all: an administrator who leaves its block out of the front page is asked for no second switch. */
    public static function offered(): bool
    {
        return SurfaceResolver::modernAvailable() && (array_column(HomeBlocks::of(ModernHome::Issue), 'shown', 'id')['yearReview'] ?? true);
    }

    /** @return array{year: int, href: string, images: list<array>}|null */
    public function invitation(Member $viewer, CarbonImmutable $now): ?array
    {
        $year = match (true) {
            $now->month === 1 && $now->day <= self::CLOSES => $now->year - 1,
            self::open($now->year, $now) => $now->year,
            default => null,
        };
        if ($year === null || ! self::offered()) {
            return null;
        }

        $choice = $this->ready($year, $now);
        if ($choice === null) {
            return null;
        }
        $months = $this->shown($viewer, $choice['months']);

        return array_sum(array_map(count(...), $months)) < self::FEWEST ? null : [
            'year' => $year,
            'href' => "/home/$year",
            'images' => array_values(array_filter(array_map(fn (array $month): ?array => HomeIssueSerializer::storyOf($month[0])['image'], $months))),
        ];
    }

    /** @return array{year: int, counts: array<string, int>, months: list<array{month: int, stories: list<array>}>}|null */
    public function page(Member $viewer, int $year, CarbonImmutable $now): ?array
    {
        if (! self::offered() || ($year >= $now->year && ! self::open($year, $now))) {
            return null;
        }

        $choice = $this->chosen($year, $now);
        [$items, $omitted] = $this->items($viewer, $choice['months'], putBack: true);
        $months = [];
        foreach ($items as $month => $all) {
            // The first in rank leads by its size; the reading order is the calendar's.
            $first = array_key_first(array_diff_key($all, $omitted));
            $stories = [];
            foreach ($all as $ref => $item) {
                $stories[] = $this->story($viewer, $item, leads: $ref === $first, omitted: isset($omitted[$ref]));
            }
            usort($stories, fn (array $a, array $b): int => $a['day'] <=> $b['day']);
            if ($stories !== []) {
                $months[] = ['month' => $month, 'stories' => $stories];
            }
        }

        return $months === [] ? null : ['year' => $year, 'counts' => $this->countsNow($choice['counts']), 'months' => $months];
    }

    /**
     * What a link to the review says, `$month` 0 for the whole year; null where the page itself has nothing to open, or where the
     * choice is still to be made.
     *
     * @return array{title: string, description: string|null, image: File|null}|null
     */
    public function quoted(Member $viewer, int $year, int $month, CarbonImmutable $now): ?array
    {
        if (! self::offered() || ($year >= $now->year && ! self::open($year, $now))) {
            return null;
        }

        // A page of a conversation can hold links to every month of a year.
        $months = $this->quoted["{$viewer->getKey()}:$year"] ??= $this->shown($viewer, $this->ready($year, $now)['months'] ?? []);
        if ($months === []) {
            return null;
        }

        $items = $month === 0 ? array_merge(...array_map(fn (array $of): array => array_slice($of, 0, 1), array_values($months))) : ($months[$month] ?? []);
        $pictures = array_filter(array_map(
            fn (HydratedItem $item): ?File => PostAttachments::partition($item->source->getRelationValue('images'))['images']->first()?->file,
            $items,
        ));
        $japanese = app()->getLocale() === 'ja';

        return [
            'title' => $month === 0
                ? __('Looking back on :year', ['year' => $year])
                : __('Looking back on :month', ['month' => CarbonImmutable::create($year, $month)->locale(app()->getLocale())->isoFormat($japanese ? 'YYYY年M月' : 'MMMM YYYY')]),
            'description' => $month === 0 || $items === [] ? null : implode(' / ', array_map(fn (HydratedItem $item): string => HomeIssueSerializer::storyOf($item)['headline'], $items)),
            'image' => array_first($pictures),
        ];
    }

    /**
     * Without the feature, its count goes too, however long ago the choice was made.
     *
     * @param  array{diaries: int, events: int, newMembers: int, newGroups: int}  $counts
     * @return array{diaries: int, events: int, newMembers: int, newGroups: int}
     */
    private function countsNow(array $counts): array
    {
        return [
            ...$counts,
            ...(Feature::Diary->enabled() ? [] : ['diaries' => 0]),
            ...(Feature::Group->enabled() ? [] : ['events' => 0, 'newGroups' => 0]),
        ];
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
        $kinds = $this->enabledKinds();

        $months = [];
        for ($start = $from; $start < $until; $start = $start->addMonth()) {
            $rows = [];
            foreach ($kinds as $kind) {
                foreach ($this->bestOf($kind, $start, $start->addMonth()->min($until)) as $row) {
                    // A picture says the most at a glance. Answers alone would favour the saddest news a community has had.
                    $rows[] = [(int) $row->pictures_count > 0, (int) $row->answers, (int) $row->member_id, new SourceRef($kind->alias(), (int) $row->id)->key()];
                }
            }
            usort($rows, fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

            // Everybody's first before anybody's second, so that a month is not one member's.
            $turn = [];
            $refs = [];
            foreach ($rows as $n => [, , $author, $ref]) {
                $turn[$author] = ($turn[$author] ?? 0) + 1;
                $refs[] = [$turn[$author], $n, $ref];
            }
            sort($refs);
            if ($refs !== []) {
                $months[$start->month] = array_column(array_slice($refs, 0, self::KEPT), 2);
            }
        }

        [$diaries, $events] = $this->kinds;

        return ['months' => $months, 'counts' => [
            'diaries' => self::within($diaries->readableByEveryMember(), $from, $until)->toBase()->getCountForPagination(),
            'events' => self::within($events->readableByEveryMember(), $from, $until)->toBase()->getCountForPagination(),
            'newMembers' => Member::query()->whereNull('owner_member_id')->where('created_at', '>=', $from)->where('created_at', '<', $until)->count(),
            'newGroups' => Group::query()->where('created_at', '>=', $from)->where('created_at', '<', $until)->count(),
        ]];
    }

    /**
     * Ranked with every member's best first already here: cut by rank alone, one member's many pictures would leave no room for anyone else.
     *
     * @return Collection<int, object{id: int, member_id: int, pictures_count: int, answers: int}>
     */
    private function bestOf(StoryCandidates $kind, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        $query = self::within($this->eligible($kind), $from, $until);
        $model = $query->getModel();
        if (! $model instanceof Diary) {
            $query->withCount('pictures');
        }
        $rows = $query->toBase();
        // The counts alone, not the bodies.
        $rows->columns = [
            $model->getQualifiedKeyName(),
            $model->qualifyColumn('member_id'),
            $model->qualifyColumn(self::dayColumn($model)).' as told_on',
            ...array_filter($rows->columns ?? [], fn (mixed $column): bool => ! is_string($column)),
        ];
        $answers = $model instanceof TimelinePost ? 'replies_count' : 'comments_count';
        $rows = DB::query()->fromSub($rows, 'counted')->select(['id', 'member_id', 'pictures_count', 'told_on', "$answers as answers"]);

        return DB::query()
            ->fromSub($rows, 'posts')
            ->select(['id', 'member_id', 'pictures_count', 'answers'])
            ->selectRaw('row_number() over (partition by member_id order by case when pictures_count > 0 then 1 else 0 end desc, answers desc, told_on desc, id desc) as turn')
            ->orderBy('turn')
            ->orderByRaw('case when pictures_count > 0 then 1 else 0 end desc')
            ->orderByDesc('answers')
            ->orderByDesc('told_on')
            ->orderByDesc('id')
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
     * a person, able to sign in, and not unwilling. One taken off is among them, to be put back.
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

        // A line in passing that nobody answered is not worth coming back.
        if ($model instanceof TimelinePost) {
            $query->where(fn (Builder $q) => $q->whereHas('pictures')->orWhereHas('replies'));
        }

        return $query;
    }

    /**
     * The posts of each month that are on the page for $viewer, best first; a month without any is left out.
     *
     * @param  array<int, list<string>>  $months
     * @return array<int, list<HydratedItem>>
     */
    private function shown(Member $viewer, array $months): array
    {
        [$items, $omitted] = $this->items($viewer, $months, putBack: false);

        return array_filter(array_map(fn (array $of): array => array_values(array_diff_key($of, $omitted)), $items));
    }

    /**
     * The posts of each month on the page for $viewer, best first, and with $putBack those taken off that $viewer may put back;
     * the second part says which those are.
     *
     * @param  array<int, list<string>>  $months
     * @return array{array<int, array<string, HydratedItem>>, array<string, true>}
     */
    private function items(Member $viewer, array $months, bool $putBack): array
    {
        $ids = [];
        foreach (array_merge(...array_values($months)) as $ref) {
            [$type, $id] = explode(':', $ref);
            $ids[$type][] = (int) $id;
        }
        $authors = [];
        foreach ($this->enabledKinds() as $kind) {
            if (isset($ids[$kind->alias()])) {
                $query = $this->eligible($kind)->whereKey($ids[$kind->alias()]);
                $model = $query->getModel();
                foreach ($query->toBase()->pluck($model->qualifyColumn('member_id'), $model->getQualifiedKeyName()) as $id => $author) {
                    $authors[$kind->alias().':'.$id] = (int) $author;
                }
            }
        }
        // Either way round, and on a board too: nobody is reminded of a person one of the two has blocked.
        $authors = array_diff($authors, BlockLookup::idsBlockedBetween($viewer));
        $omitted = LookBackOmissions::among($ids);
        $mayPutBack = fn (string $ref): bool => $putBack && ($authors[$ref] === (int) $viewer->getKey() || $viewer->canAccessAdmin());

        // Cut before the rows are read whole: far more are kept than shown.
        $told = [];
        foreach ($months as $month => $refs) {
            $refs = array_filter($refs, fn (string $ref): bool => isset($authors[$ref]));
            $on = array_filter($refs, fn (string $ref): bool => ! isset($omitted[$ref]));
            $told[$month] = [...array_slice($on, 0, self::SHOWN), ...array_filter(array_diff($refs, $on), $mayPutBack)];
        }

        $hydrated = [];
        foreach ($this->show->resolve($viewer, collect(array_merge(...array_values($told)))->map(function (string $ref): HomeIssueItem {
            [$type, $id] = explode(':', $ref);

            return new HomeIssueItem(['section' => HomeIssueSection::Stories, 'source_type' => $type, 'source_id' => (int) $id]);
        }))->items(HomeIssueSection::Stories) as $item) {
            $hydrated[SourceRef::of($item->source)->key()] = $item;
        }

        return [
            array_map(fn (array $refs): array => array_filter(array_combine($refs, array_map(fn (string $ref): ?HydratedItem => $hydrated[$ref] ?? null, $refs))), $told),
            $omitted,
        ];
    }

    /** @return array<int, StoryCandidates> */
    private function enabledKinds(): array
    {
        return array_filter($this->kinds, fn (StoryCandidates $kind): bool => HomeIssueSection::Stories->unit($kind->alias())?->enabled() ?? true);
    }

    private function story(Member $viewer, HydratedItem $item, bool $leads, bool $omitted): array
    {
        $source = $item->source;

        return [
            ...HomeIssueSerializer::storyOf($item),
            'day' => CarbonImmutable::parse($source->getAttribute(self::dayColumn($source)))->toDateString(),
            'source' => $source->getMorphClass(),
            'leads' => $leads,
            'omitted' => $omitted,
            'mayOmit' => LookBackOmissions::mayOmit($viewer, $source),
        ];
    }

    /** An event is told on the day it was held, not the day it was announced. */
    private static function dayColumn(Model $source): string
    {
        return $source instanceof GroupEvent ? 'open_date' : 'created_at';
    }
}
