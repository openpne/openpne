<?php

declare(strict_types=1);

namespace App\Features\Home\Queries;

use App\Features\Block\BlockLookup;
use App\Features\Home\Data\OnThisDayStory;
use App\Features\Home\Data\SourceRef;
use App\Features\Home\HomeIssueSection;
use App\Features\Home\OnThisDayOmissions;
use App\Models\GroupEvent;
use App\Models\HomeIssueItem;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\OnThisDayPosts;
use App\Support\PreferenceKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * One story of the same day some years ago, the same for every member, or of the nearest day of the week before it that has
 * one (docs/internals/home-issues.md, "On this day").
 */
final class OnThisDay
{
    /** How long a story stays when no newer day has one: a small site is not read every day. */
    public const DAYS_BACK = 6;

    private const YEARS = 30;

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

    public function __invoke(Member $viewer, CarbonImmutable $now): ?OnThisDayStory
    {
        // The choice is made once a day, so that everybody meets the same story however the comments go. Only which row it
        // is and how old are kept; whether it may be shown is asked at every reading.
        $key = 'home.on-this-day.'.$now->toDateString();
        $chosen = Cache::get($key);
        if (! is_string($chosen)) {
            $chosen = $this->choose($now);
            // A store that cannot be written costs the next reader a choice, not this one the page.
            rescue(fn () => Cache::put($key, $chosen, $now->addDay()->startOfDay()));
        }
        if ($chosen === '') {
            return null;
        }
        [$ref, $years] = explode('|', $chosen);
        $source = SourceRef::tryParse($ref);
        $kind = collect($this->kinds)->first(fn (StoryCandidates $kind): bool => $kind->alias() === $source?->type);

        if ($source === null || $kind === null || ! $this->eligible($kind)->whereKey($source->id)->exists()) {
            return null;
        }

        $item = $this->show->resolve($viewer, collect([new HomeIssueItem([
            'section' => HomeIssueSection::Stories,
            'source_type' => $source->type,
            'source_id' => $source->id,
        ])]))->items(HomeIssueSection::Stories)[0] ?? null;
        $author = $item?->source->getRelationValue('member');

        // Either way round, and on a board too: nobody is reminded of a person one of the two has blocked.
        if ($item === null || ! $author instanceof Member || BlockLookup::hasAnyBlockBetween($viewer, $author)) {
            return null;
        }

        return new OnThisDayStory(
            $item,
            CarbonImmutable::parse($item->source->getAttribute(self::dayColumn($item->source))),
            (int) $years,
            OnThisDayOmissions::mayOmit($viewer, $item->source),
        );
    }

    /** The row and its age in years, or an empty string, which a cache keeps where it would not keep a null. */
    private function choose(CarbonImmutable $now): string
    {
        for ($back = 0; $back <= self::DAYS_BACK; $back++) {
            $day = $now->startOfDay()->subDays($back);
            $best = null;

            foreach ($this->kinds as $kind) {
                if (! (HomeIssueSection::Stories->unit($kind->alias())?->enabled() ?? true)) {
                    continue;
                }
                $row = $this->bestOf($kind, $day);
                if ($row === null) {
                    continue;
                }
                // A picture says the most at a glance. Comments alone would favour the saddest news a community has had.
                $rank = [(int) $row->getAttribute('pictures_count') > 0, (int) $row->getAttribute('comments_count') + (int) $row->getAttribute('replies_count')];
                if ($best === null || $rank > $best[0]) {
                    $best = [$rank, SourceRef::of($row)->key().'|'.($day->year - CarbonImmutable::parse($row->getAttribute(self::dayColumn($row)))->year)];
                }
            }

            if ($best !== null) {
                return $best[1];
            }
        }

        return '';
    }

    private function bestOf(StoryCandidates $kind, CarbonImmutable $day): ?Model
    {
        $query = $this->eligible($kind)->withCount('pictures');
        $model = $query->getModel();
        $column = $model->qualifyColumn(self::dayColumn($model));
        $answers = $model instanceof TimelinePost ? 'replies_count' : 'comments_count';

        $query->where(function (Builder $any) use ($column, $day, $model): void {
            // Never true, for a day no year of the range has.
            $any->whereRaw('1 = 0');
            foreach (self::sameDays($day) as [$from, $until]) {
                $any->orWhere(fn (Builder $q) => $model instanceof GroupEvent
                    ? $q->where($column, '>=', $from->toDateString())->where($column, '<', $until->toDateString())
                    : $q->where($column, '>=', $from)->where($column, '<', $until));
            }
        });

        return $query
            ->orderByRaw('case when pictures_count > 0 then 1 else 0 end desc')
            ->orderByDesc($answers)
            ->orderByDesc($column)
            ->orderByDesc($model->getQualifiedKeyName())
            ->first();
    }

    /**
     * What may come back at all, whoever reads: open to every member as a story of an issue is, and its author still here,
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
            ->where('member_preferences.key', PreferenceKey::OnThisDay->value)
            ->where('member_preferences.value', OnThisDayPosts::LeftOut->value));
        OnThisDayOmissions::exclude($query->getQuery(), $kind->alias(), $model->getQualifiedKeyName());

        // A line in passing that nobody answered is not worth coming back.
        if ($model instanceof TimelinePost) {
            $query->where(fn (Builder $q) => $q->whereHas('pictures')->orWhereHas('replies'));
        }

        return $query;
    }

    /** An event comes back on the day it was held, not the day it was announced. */
    private static function dayColumn(Model $source): string
    {
        return $source instanceof GroupEvent ? 'open_date' : 'created_at';
    }

    /**
     * February 29 is kept on March 1 in a common year, as a birthday is.
     *
     * @return list<array{CarbonImmutable, CarbonImmutable}> from the start of the day to the start of the next
     */
    private static function sameDays(CarbonImmutable $day): array
    {
        $days = [];
        for ($year = $day->year - 1; $year >= $day->year - self::YEARS; $year--) {
            if (! checkdate($day->month, $day->day, $year)) {
                continue;
            }
            $same = $day->setDate($year, $day->month, $day->day)->startOfDay();
            $from = $day->month === 3 && $day->day === 1 && ! $day->isLeapYear() && $same->isLeapYear() ? $same->subDay() : $same;
            $days[] = [$from, $same->addDay()->startOfDay()];
        }

        return $days;
    }
}
