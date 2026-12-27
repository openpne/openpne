<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Database\StoredTime;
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
use App\Models\GroupMessage;
use App\Models\GroupTopic;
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
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A few posts of each month of a year, the same for every member (docs/internals/home-issues.md, "The year in review").
 *
 * `around` names what a message is read with, by its id; `talkLed` says that talk is where this site lives.
 *
 * @phpstan-type Counts array{diaries: int, events: int, talk: int, newMembers: int, newGroups: int}
 * @phpstan-type Choice array{posts: array<int, list<string>>, talk: array<int, list<string>>, around: array<int, list<int>>, talkLed: bool, counts: Counts}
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

    /** With so many messages for each post, a month has room for talk however many posts it has. */
    private const TALK_LED = 10;

    private const TALK_LED_ROOM = 2;

    private const ON_PAPER = 10;

    /** Enough of each member's messages of a month that one day's do not hide the other days'. */
    private const MOMENTS_OF_EACH = 100;

    private const MOMENTS = 1000;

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
        private readonly TalkMoments $talk,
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
        $months = $this->shown($viewer, $choice);

        return array_sum(array_map(count(...), $months)) < self::FEWEST ? null : [
            'year' => $year,
            'href' => "/home/$year",
            'images' => array_values(array_filter(array_map(fn (array $month): ?array => array_first(array_filter(array_map(fn (HydratedItem $item): ?array => self::card($item)['image'], $month))), $months))),
        ];
    }

    /** @return array{year: int, counts: array<string, int>, months: list<array{month: int, stories: list<array>}>}|null */
    public function page(Member $viewer, int $year, CarbonImmutable $now): ?array
    {
        if (! self::offered() || ($year >= $now->year && ! self::open($year, $now))) {
            return null;
        }

        $choice = $this->chosen($year, $now);
        [$items, $omitted] = $this->items($viewer, $choice, putBack: true);
        $months = [];
        foreach ($items as $month => $all) {
            $stories = [];
            foreach ($all as $ref => $item) {
                $stories[$ref] = $this->story($viewer, $item, omitted: isset($omitted[$ref]));
            }
            // The first in rank leads by its size; the reading order is the calendar's.
            $on = array_filter($stories, fn (array $story): bool => ! $story['omitted']);
            $first = array_find_key($on, fn (array $story): bool => $story['image'] !== null);
            if ($first !== null) {
                $stories[$first]['leads'] = true;
            }
            usort($stories, fn (array $a, array $b): int => [$a['day'], $a['createdAt']] <=> [$b['day'], $b['createdAt']]);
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
        $months = $this->quoted["{$viewer->getKey()}:$year"] ??= ($choice = $this->ready($year, $now)) === null ? [] : $this->shown($viewer, $choice);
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
            'description' => $month === 0 ? null : (implode(' / ', array_filter(array_map(function (HydratedItem $item): string {
                $card = self::card($item);

                return ($card['wordless'] ?? false) ? '' : $card['headline'];
            }, $items))) ?: null),
            'image' => array_first($pictures),
        ];
    }

    /**
     * Without the feature, its count goes too, however long ago the choice was made.
     *
     * @param  Counts  $counts
     * @return Counts
     */
    private function countsNow(array $counts): array
    {
        return [
            ...$counts,
            ...(Feature::Diary->enabled() ? [] : ['diaries' => 0]),
            ...(Feature::GroupTalk->enabled() ? [] : ['talk' => 0]),
            ...(Feature::GroupEvent->enabled() ? [] : ['events' => 0]),
            ...(Feature::Group->enabled() ? [] : ['newGroups' => 0]),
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
        return "home.year-in-review.$year".($year < $now->year ? '' : '.'.$now->toDateString());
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

        $posts = [];
        $talk = [];
        for ($start = $from; $start < $until; $start = $start->addMonth()) {
            $rows = [];
            foreach ($kinds as $kind) {
                foreach ($this->bestOf($kind, $start, $start->addMonth()->min($until)) as $row) {
                    // A picture says the most at a glance. Answers alone would favour the saddest news a community has had.
                    $rows[] = [(int) $row->pictures_count > 0, (int) $row->answers, (int) $row->member_id, new SourceRef($kind->alias(), (int) $row->id)->key()];
                }
            }
            usort($rows, fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
            $posts[$start->month] = self::inTurn(array_map(fn (array $row): array => [$row[3], [$row[2]]], $rows));

            if (Feature::GroupTalk->enabled()) {
                $moments = $this->talk->best($this->byWilling(...), $start, $start->addMonth()->min($until), self::MOMENTS_OF_EACH, self::MOMENTS)
                    ->sort(fn (object $a, object $b): int => [$b->pictures_count > 0, $b->answers] <=> [$a->pictures_count > 0, $a->answers]);
                $answers = $moments->pluck('in_reply_to_id', 'id');
                $talk[$start->month] = self::inTurn($moments
                    // A question and its answers are one conversation, which its best is read with the rest of.
                    ->unique(function (object $row) use ($answers): int {
                        for ($id = (int) $row->id; ($answers[$id] ?? null) !== null; $id = (int) $answers[$id]);

                        return $id;
                    })
                    // A day out is one memory, however many sent pictures of it.
                    ->map(fn (object $row): array => [new SourceRef(TalkMoments::alias(), (int) $row->id)->key(), [(int) $row->member_id, StoredTime::parse((string) $row->told_on)->toDateString()]])
                    ->values()->all());
            }
        }

        [$diaries, $events, $topics, $timeline] = $this->kinds;
        $many = fn (Builder $query): int => self::within($query, $from, $until)->toBase()->getCountForPagination();
        $counts = [
            'diaries' => $many($diaries->readableByEveryMember()),
            'events' => $many($events->readableByEveryMember()),
            'talk' => $many(TalkMoments::inOpenRooms()),
            'newMembers' => Member::query()->whereNull('owner_member_id')->where('created_at', '>=', $from)->where('created_at', '<', $until)->count(),
            'newGroups' => Group::query()->where('created_at', '>=', $from)->where('created_at', '<', $until)->count(),
        ];

        return [
            'posts' => array_filter($posts),
            'talk' => array_filter($talk),
            'around' => $this->talk->around(array_map(fn (string $ref): int => (int) explode(':', $ref)[1], array_merge(...array_values($talk))), $this->byWilling(...)),
            // An AI account can fill a room by itself, and none of it is ever shown here.
            'talkLed' => self::TALK_LED * ($counts['diaries'] + $counts['events'] + $many($topics->readableByEveryMember()) + $many($timeline->readableByEveryMember())) <= $counts['talk'] - $many(TalkMoments::inOpenRooms()->whereIn('group_messages.member_id', Member::query()->select('id')->whereNotNull('owner_member_id'))),
            'counts' => $counts,
        ];
    }

    /**
     * Everybody's first before anybody's second, so that a month is not one member's.
     *
     * @param  list<array{string, list<int|string>}>  $ranked  each with what takes turns
     * @return list<string>
     */
    private static function inTurn(array $ranked): array
    {
        $taken = [];
        $refs = [];
        while ($ranked !== [] && count($refs) < self::KEPT) {
            $best = null;
            foreach ($ranked as $n => [, $of]) {
                $had = array_map(fn (int|string $one): int => $taken[$one] ?? 0, $of);
                $turn = [max($had), array_sum($had)];
                if ($best === null || $turn < $best[0]) {
                    $best = [$turn, $n];
                }
            }
            [$ref, $of] = $ranked[$best[1]];
            unset($ranked[$best[1]]);
            $refs[] = $ref;
            foreach ($of as $one) {
                $taken[$one] = ($taken[$one] ?? 0) + 1;
            }
        }

        return $refs;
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
        $query = $this->byWilling($query, $model->qualifyColumn('member_id'));

        // One kept from talk holds the words of others, who may each be unwilling or blocked, and the talk itself is asked about each.
        if ($model instanceof GroupTopic) {
            $query->whereNull($model->qualifyColumn('talk_from_id'))->whereNull($model->qualifyColumn('talk_to_id'));
        }

        // A line in passing that nobody answered is not worth coming back.
        if ($model instanceof TimelinePost) {
            $query->where(fn (Builder $q) => $q->whereHas('pictures')->orWhereHas('replies'));
        }

        return $query;
    }

    /**
     * @template TQuery of Builder|QueryBuilder
     *
     * @param  TQuery  $query
     * @param  string  $author  the column with whose it is
     * @return TQuery
     */
    private function byWilling(Builder|QueryBuilder $query, string $author): Builder|QueryBuilder
    {
        return $query->whereExists(DB::table('members')
            ->whereColumn('members.id', $author)
            ->where('members.is_login_rejected', false)
            ->whereNull('members.withdrawal_started_at')
            ->whereNull('members.owner_member_id'))
            ->whereNotExists(DB::table('member_preferences')
                ->whereColumn('member_preferences.member_id', $author)
                ->where('member_preferences.key', PreferenceKey::LookBack->value)
                ->where('member_preferences.value', LookBackPosts::LeftOut->value));
    }

    /**
     * The posts of each month that are on the page for $viewer, best first; a month without any is left out.
     *
     * @param  Choice  $choice
     * @return array<int, list<HydratedItem>>
     */
    private function shown(Member $viewer, array $choice): array
    {
        [$items, $omitted] = $this->items($viewer, $choice, putBack: false);

        return array_filter(array_map(fn (array $of): array => array_values(array_diff_key($of, $omitted)), $items));
    }

    /**
     * The posts of each month on the page for $viewer, best first, and with $putBack those taken off that $viewer may put back;
     * the second part says which those are.
     *
     * @param  Choice  $choice
     * @return array{array<int, array<string, HydratedItem>>, array<string, true>}
     */
    private function items(Member $viewer, array $choice, bool $putBack): array
    {
        $ids = [];
        foreach (array_merge(...array_values($choice['posts']), ...array_values($choice['talk'])) as $ref) {
            [$type, $id] = explode(':', $ref);
            $ids[$type][] = (int) $id;
        }
        $said = TalkMoments::alias();
        if (isset($ids[$said])) {
            $ids[$said] = array_values(array_unique([...$ids[$said], ...array_merge(...array_values($choice['around']))]));
        }
        $eligible = Feature::GroupTalk->enabled() ? [$said => fn (): Builder => $this->byWilling($this->talk->readableByEveryMember(), 'group_messages.member_id')] : [];
        foreach ($this->enabledKinds() as $kind) {
            $eligible[$kind->alias()] = fn (): Builder => $this->eligible($kind);
        }
        $authors = [];
        foreach (array_intersect_key($eligible, $ids) as $type => $query) {
            $query = $query()->whereKey($ids[$type]);
            $model = $query->getModel();
            foreach ($query->toBase()->pluck($model->qualifyColumn('member_id'), $model->getQualifiedKeyName()) as $id => $author) {
                $authors["$type:$id"] = (int) $author;
            }
        }
        // Either way round, and on a board too: nobody is reminded of a person one of the two has blocked.
        $authors = array_diff($authors, BlockLookup::idsBlockedBetween($viewer));
        $omitted = LookBackOmissions::among($ids);
        $mayPutBack = fn (string $ref): bool => $putBack && ($authors[$ref] === (int) $viewer->getKey() || $viewer->canAccessAdmin());

        // Cut before the rows are read whole: far more are kept than shown.
        $told = [];
        foreach (range(1, 12) as $month) {
            $room = self::SHOWN;
            $told[$month] = [];
            foreach (['posts', 'talk'] as $of) {
                $refs = array_filter($choice[$of][$month] ?? [], fn (string $ref): bool => isset($authors[$ref]));
                $on = array_filter($refs, fn (string $ref): bool => ! isset($omitted[$ref]));
                $shown = array_slice($on, 0, $room);
                $told[$month] = [...$told[$month], ...$shown, ...array_filter(array_diff($refs, $on), $mayPutBack)];
                $room = max($choice['talkLed'] ? self::TALK_LED_ROOM : 0, $room - count($shown));
            }
        }
        $all = array_merge(...$told);

        $hydrated = [];
        foreach ($this->show->resolve($viewer, collect($all)->reject(fn (string $ref): bool => str_starts_with($ref, "$said:"))->map(function (string $ref): HomeIssueItem {
            [$type, $id] = explode(':', $ref);

            return new HomeIssueItem(['section' => HomeIssueSection::Stories, 'source_type' => $type, 'source_id' => (int) $id]);
        }))->items(HomeIssueSection::Stories) as $item) {
            $hydrated[SourceRef::of($item->source)->key()] = $item;
        }

        // What a message is read with is held to the same as the message.
        $around = fn (int $id): array => array_filter($choice['around'][$id] ?? [], fn (int $line): bool => isset($authors["$said:$line"]) && ! isset($omitted["$said:$line"]));
        $spoken = array_map(fn (string $ref): int => (int) explode(':', $ref)[1], array_values(array_filter($all, fn (string $ref): bool => str_starts_with($ref, "$said:"))));
        $messages = $this->talk->read(array_values(array_unique([...$spoken, ...array_merge(...array_map($around, $spoken))])));
        foreach ($spoken as $id) {
            if ($messages->has($id)) {
                $lines = array_values(array_filter(array_map(fn (int $line): ?GroupMessage => $messages->get($line), $around($id))));
                $hydrated["$said:$id"] = new HydratedItem(new HomeIssueItem, $messages[$id], $this->talk->story($viewer, $messages[$id], $lines));
            }
        }

        return [
            array_map(fn (array $refs): array => array_filter(array_combine($refs, array_map(fn (string $ref): ?HydratedItem => $hydrated[$ref] ?? null, $refs))), $told),
            $omitted,
        ];
    }

    /**
     * What a month has for paper, best first: chosen as a month of the review is, but more of it, and made anew at every asking,
     * so that nothing taken back since is printed. Who blocks whom is not asked: one print goes from hand to hand.
     *
     * @return list<HydratedItem>
     */
    public function forPaper(Member $viewer, CarbonImmutable $month): array
    {
        $from = $month->startOfMonth();
        $until = $from->addMonth();

        $rows = [];
        $posts = 0;
        foreach ($this->enabledKinds() as $kind) {
            foreach ($this->bestOf($kind, $from, $until) as $row) {
                $rows[] = [(int) $row->pictures_count > 0, (int) $row->answers, (int) $row->member_id, new SourceRef($kind->alias(), (int) $row->id)->key()];
            }
            $posts += self::within($kind->readableByEveryMember(), $from, $until)->toBase()->getCountForPagination();
        }
        usort($rows, fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        $refs = $this->notOmitted(self::inTurn(array_map(fn (array $row): array => [$row[3], [$row[2]]], $rows)));

        $said = [];
        if (Feature::GroupTalk->enabled()) {
            $moments = $this->talk->best($this->byWilling(...), $from, $until, self::MOMENTS_OF_EACH, self::MOMENTS)
                ->sort(fn (object $a, object $b): int => [$b->pictures_count > 0, $b->answers] <=> [$a->pictures_count > 0, $a->answers]);
            $answers = $moments->pluck('in_reply_to_id', 'id');
            $said = $this->notOmitted(self::inTurn($moments
                ->unique(function (object $row) use ($answers): int {
                    for ($id = (int) $row->id; ($answers[$id] ?? null) !== null; $id = (int) $answers[$id]);

                    return $id;
                })
                ->map(fn (object $row): array => [new SourceRef(TalkMoments::alias(), (int) $row->id)->key(), [(int) $row->member_id, StoredTime::parse((string) $row->told_on)->toDateString()]])
                ->values()->all()));
        }
        $talkLed = self::TALK_LED * $posts <= self::within(TalkMoments::inOpenRooms(), $from, $until)->toBase()->getCountForPagination();
        $room = $talkLed ? intdiv(self::ON_PAPER, 2) : 0;
        $refs = array_slice($refs, 0, self::ON_PAPER - min($room, count($said)));
        $said = array_slice($said, 0, self::ON_PAPER - count($refs));

        $found = [];
        foreach ($this->show->resolve($viewer, collect($refs)->map(function (string $ref): HomeIssueItem {
            [$type, $id] = explode(':', $ref);

            return new HomeIssueItem(['section' => HomeIssueSection::Stories, 'source_type' => $type, 'source_id' => (int) $id]);
        }))->items(HomeIssueSection::Stories) as $item) {
            $found[SourceRef::of($item->source)->key()] = $item;
        }

        $ids = array_map(fn (string $ref): int => (int) explode(':', $ref)[1], $said);
        $around = array_map(
            fn (array $lines): array => array_map(fn (string $ref): int => (int) explode(':', $ref)[1], $this->notOmitted(array_map(fn (int $id): string => new SourceRef(TalkMoments::alias(), $id)->key(), $lines))),
            $this->talk->around($ids, $this->byWilling(...)),
        );
        $messages = $this->talk->read(array_values(array_unique([...$ids, ...array_merge(...array_values($around))])));
        foreach ($ids as $id) {
            $lines = array_values(array_filter(array_map(fn (int $line): ?GroupMessage => $messages->get($line), $around[$id] ?? [])));
            $found[TalkMoments::alias().":$id"] = new HydratedItem(new HomeIssueItem, $messages[$id], $this->talk->story($viewer, $messages[$id], $lines));
        }

        // A month of talk leads with talk.
        return array_values(array_filter(array_map(fn (string $ref): ?HydratedItem => $found[$ref] ?? null, $talkLed ? [...$said, ...$refs] : [...$refs, ...$said])));
    }

    /**
     * @param  list<string>  $refs
     * @return list<string>
     */
    private function notOmitted(array $refs): array
    {
        $ids = [];
        foreach ($refs as $ref) {
            [$type, $id] = explode(':', $ref);
            $ids[$type][] = (int) $id;
        }
        $omitted = LookBackOmissions::among($ids);

        return array_values(array_filter($refs, fn (string $ref): bool => ! isset($omitted[$ref])));
    }

    /** @return array<int, StoryCandidates> */
    private function enabledKinds(): array
    {
        return array_filter($this->kinds, fn (StoryCandidates $kind): bool => HomeIssueSection::Stories->unit($kind->alias())?->enabled() ?? true);
    }

    /** @return array<string, mixed> */
    private static function card(HydratedItem $item): array
    {
        return $item->source instanceof GroupMessage ? $item->extra : HomeIssueSerializer::storyOf($item);
    }

    private function story(Member $viewer, HydratedItem $item, bool $omitted): array
    {
        $source = $item->source;

        return [
            ...self::card($item),
            'day' => CarbonImmutable::parse($source->getAttribute(self::dayColumn($source)))->toDateString(),
            'source' => $source->getMorphClass(),
            'leads' => false,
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
