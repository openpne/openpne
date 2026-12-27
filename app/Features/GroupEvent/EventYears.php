<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

use App\Features\GroupEvent\Serializers\GroupEventSerializer;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Files\PostAttachments;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventSeries;
use App\Models\GroupMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The same occasion year by year. Everything shown was written for its own year already: nobody is asked to
 * write anything for the years after.
 */
final class EventYears
{
    /** Days apart in the calendar that the same occasion may fall. */
    private const DRIFT = 45;

    /** An occasion this long ago is taken for a yearly one when a new event is made from it. */
    private const LONG_AGO = 270;

    private const COMMENTS = 200;

    public static function looksYearly(GroupEvent $source): bool
    {
        return $source->group_event_series_id !== null || $source->open_date->diffInDays(now()) >= self::LONG_AGO;
    }

    /** @return int how many events the occasion has had, this one included; 0 for one in no series */
    public static function beside(GroupEvent $event): int
    {
        return $event->group_event_series_id === null ? 0 : GroupEvent::query()->where('group_event_series_id', $event->group_event_series_id)->count();
    }

    /**
     * Events of the group in other years, around the same day. `alike` are those whose name is the same but for its numbers.
     *
     * @return list<array{id: int, name: string, openDate: string, alike: bool}>
     */
    public static function candidates(GroupEvent $event): array
    {
        $bare = self::bareName($event->name);

        return GroupEvent::query()->where('group_id', $event->group_id)->whereKeyNot($event->getKey())
            ->when($event->group_event_series_id !== null, fn ($query) => $query->where(fn ($other) => $other->whereNull('group_event_series_id')->orWhere('group_event_series_id', '!=', $event->group_event_series_id)))
            ->orderByDesc('open_date')->orderByDesc('id')->limit(200)->get(['id', 'name', 'open_date'])
            ->filter(fn (GroupEvent $other): bool => $other->open_date->year !== $event->open_date->year && self::daysOff($event->open_date, $other->open_date) <= self::DRIFT)
            ->map(fn (GroupEvent $other): array => [
                'id' => $other->getKey(),
                'name' => $other->name,
                'openDate' => $other->open_date->format('Y-m-d'),
                'alike' => $bare !== '' && self::bareName($other->name) === $bare,
            ])
            ->sortByDesc('alike')->values()->all();
    }

    /** @param  list<int>  $ids  events of the same group; one that is in another series brings all of that along */
    public static function link(GroupEvent $event, array $ids): void
    {
        DB::transaction(function () use ($event, $ids): void {
            $events = GroupEvent::query()->where('group_id', $event->group_id)->whereKey([$event->getKey(), ...$ids])->lockForUpdate()->get();
            if ($events->count() < 2) {
                return;
            }
            $series = $events->pluck('group_event_series_id')->filter()->unique()->values();
            $kept = $series->first() ?? GroupEventSeries::create(['group_id' => $event->group_id])->getKey();
            // Without the model, so that no event reads as edited.
            GroupEvent::query()->toBase()->whereIn('id', $events->modelKeys())->update(['group_event_series_id' => $kept]);
            if ($series->count() > 1) {
                GroupEvent::query()->toBase()->whereIn('group_event_series_id', $series->slice(1)->all())->update(['group_event_series_id' => $kept]);
                GroupEventSeries::query()->whereKey($series->slice(1)->all())->delete();
            }
        });
    }

    public static function unlink(GroupEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            $series = $event->group_event_series_id;
            GroupEvent::query()->toBase()->where('id', $event->getKey())->update(['group_event_series_id' => null]);
            if ($series !== null && GroupEvent::query()->where('group_event_series_id', $series)->count() < 2) {
                GroupEventSeries::query()->whereKey($series)->delete();
            }
        });
    }

    /** @return list<array<string, mixed>> oldest first */
    public static function of(GroupEvent $event, bool $talkIsOpen): array
    {
        $events = GroupEvent::query()->where('group_event_series_id', $event->group_event_series_id ?? 0)
            ->with(['images.file', 'member.avatar.file', 'participants.avatar.file'])
            ->withCount(GroupEvent::HEADS)
            ->orderBy('open_date')->orderBy('id')->get();
        $comments = GroupEventComment::query()->whereIntegerInRaw('group_event_id', $events->modelKeys())
            ->with(['member.avatar.file', 'images.file'])->orderBy('number')->get()->groupBy('group_event_id');

        return $events->map(fn (GroupEvent $one): array => self::year($one, $comments->get($one->getKey(), collect())->take(self::COMMENTS), $talkIsOpen))->all();
    }

    /**
     * @param  Collection<int, GroupEventComment>  $comments
     * @return array<string, mixed>
     */
    private static function year(GroupEvent $event, Collection $comments, bool $talkIsOpen): array
    {
        $day = $event->open_date->format('Y-m-d');
        $dayOf = static fn (Carbon $at): string => $at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d');
        $pictures = PostAttachments::partition($event->images)['images']
            ->concat($comments->flatMap(fn (GroupEventComment $comment) => PostAttachments::partition($comment->images)['images']));
        $said = static fn (GroupEventComment $comment): array => [
            'id' => $comment->getKey(),
            'day' => $dayOf($comment->created_at),
            'body' => $comment->body,
            'author' => $comment->member === null ? null : MemberRefSerializer::ref($comment->member),
            'byOrganizer' => $comment->member_id !== null && $comment->member_id === $event->member_id,
        ];
        $from = Carbon::parse($day, config('app.timezone'));

        return [
            'id' => $event->getKey(),
            'name' => $event->name,
            'openDate' => $day,
            'openTime' => $event->open_time,
            'area' => $event->area ?? '',
            'body' => $event->body,
            'announced' => $dayOf($event->created_at),
            'deadline' => $event->application_deadline?->format('Y-m-d'),
            'organizer' => $event->member === null ? null : MemberRefSerializer::ref($event->member),
            'headcount' => $event->headcount(),
            'people' => $event->participants->map(MemberRefSerializer::ref(...))->values()->all(),
            'pictures' => $pictures->map(GroupEventSerializer::image(...))->values()->all(),
            'before' => $comments->filter(fn (GroupEventComment $c): bool => $dayOf($c->created_at) < $day)->map($said)->values()->all(),
            'after' => $comments->filter(fn (GroupEventComment $c): bool => $dayOf($c->created_at) >= $day)->map($said)->values()->all(),
            'talked' => $talkIsOpen && GroupMessage::query()->where('group_id', $event->group_id)
                ->whereBetween('created_at', [$from->copy()->utc(), $from->copy()->addDay()->subSecond()->utc()])->exists(),
        ];
    }

    /** 「第8回 川べりの花見 2026」 and 「第7回 川べりの花見 2025」 are one. */
    private static function bareName(string $name): string
    {
        $name = mb_convert_kana($name, 'as');
        $name = preg_replace('/第?\s*[0-9〇一二三四五六七八九十]+\s*(?:回|年度|年|周年|月|日|th|st|nd|rd)?/iu', ' ', $name) ?? $name;

        return mb_strtolower(Str::trim(preg_replace('/[\s\p{P}\p{S}]+/u', ' ', $name) ?? $name));
    }

    /** Days between the two in the calendar, whatever their years. */
    private static function daysOff(Carbon $a, Carbon $b): int
    {
        $off = abs($a->dayOfYear - $b->dayOfYear);

        return min($off, 365 - $off);
    }
}
