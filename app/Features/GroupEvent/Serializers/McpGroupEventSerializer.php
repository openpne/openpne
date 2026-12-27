<?php

declare(strict_types=1);

namespace App\Features\GroupEvent\Serializers;

use App\Features\Group\Serializers\McpBoardSerializer;
use App\Features\GroupEvent\EventNonMembers;
use App\Features\GroupEvent\EventSlots;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Features\Reactions\Serializers\McpReactionSerializer;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventWait;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;

class McpGroupEventSerializer
{
    /** The highest page list-events serves; a deeper OFFSET is refused rather than scanned. */
    public const MAX_PAGE = 1000;

    /** Past this read-event has the exact count and no more names, as read-poll does. */
    public const MAX_PARTICIPANTS = 100;

    /**
     * Callers load `group`, `member`, `comments_count`, the counts of GroupEvent::HEADS, `participating`, `slots_exists` and `waiting` on every row.
     *
     * @param  LengthAwarePaginator<int, GroupEvent>  $page
     * @return array{events: list<array<string, mixed>>, page: int, hasMore: bool}
     */
    public static function events(LengthAwarePaginator $page): array
    {
        return [
            'events' => $page->getCollection()->map(fn (GroupEvent $event): array => [
                'eventId' => (int) $event->getKey(),
                ...McpBoardSerializer::group($event),
                'title' => $event->name,
                'excerpt' => BodyRenderer::excerpt($event->body, $event->format),
                ...self::arrangements($event),
                // Free text up to the column's 64 KB each, on every row of a page.
                'dateNote' => self::shortened($event->open_date_comment),
                'place' => self::shortened($event->area),
                'participantCount' => $event->headcount(),
                'participating' => (bool) $event->getAttribute('participating'),
                'waiting' => (bool) $event->getAttribute('waiting'),
                'commentCount' => (int) $event->comments_count,
                'hasSlots' => (bool) $event->getAttribute('slots_exists'),
                'hasPoll' => McpPollSerializer::has($event),
                ...McpBoardSerializer::author($event->member),
                ...McpBoardSerializer::times($event),
            ])->values()->all(),
            'page' => $page->currentPage(),
            'hasMore' => $page->hasMorePages() && $page->currentPage() < self::MAX_PAGE,
        ];
    }

    /**
     * @param  Collection<int, Member>  $participants  in the order they joined, at most MAX_PARTICIPANTS
     * @param  Collection<int, GroupEventComment>  $comments  ascending by id, at most one page
     * @param  list<array{emoji: string, count: int, mine: bool}>  $reactions  the event's own
     * @param  array<int, list<array{emoji: string, count: int, mine: bool}>>  $commentReactions  keyed by comment id
     * @return array<string, mixed>
     */
    public static function detail(GroupEvent $event, Collection $participants, Collection $comments, bool $hasMoreComments, ?int $after, Member $viewer, array $reactions, array $commentReactions): array
    {
        $slots = EventSlots::overview($event);
        $nonMembers = EventNonMembers::shownTo($event, $viewer);
        $waiting = EventWaitingList::everyoneOf($event)->with('member')->when($slots === [], static fn ($query) => $query->whereNull('group_event_slot_id'), static fn ($query) => $query->whereNotNull('group_event_slot_id'))->limit(self::MAX_PARTICIPANTS)->get();
        $event->loadCount(['comments', ...GroupEvent::HEADS, 'pictures', 'nonPictures']);

        return [
            'eventId' => (int) $event->getKey(),
            ...McpBoardSerializer::group($event),
            'title' => $event->name,
            'body' => BodyRenderer::plainText($event->body, $event->format),
            'poll' => McpPollSerializer::of($event, $viewer),
            ...self::arrangements($event),
            'participantCount' => $event->headcount(),
            'nonMemberCount' => $nonMembers['count'],
            'participating' => $event->isParticipant($viewer),
            'waitingCount' => $slots === [] ? EventWaitingList::countOf($event) : array_sum(array_column($slots, 'waitingCount')),
            'waitingPosition' => EventWaitingList::positionOf($event, $viewer),
            'slots' => self::slots($slots),
            'slotId' => $event->slots->isEmpty() ? null : EventSlots::of($event, $viewer)?->getKey(),
            'participants' => $participants->map(static fn (Member $member): array => self::person($member, $member->pivot->group_event_slot_id))->values()->all(),
            'nonMembers' => $nonMembers['people'] === null ? null : array_map(static fn (array $person): array => ['name' => $person['name'], 'slotId' => $person['slotId']], $nonMembers['people']),
            'waitingMembers' => $waiting->map(static fn (GroupEventWait $wait): array => self::person($wait->member, $wait->group_event_slot_id))->values()->all(),
            'commentCount' => (int) $event->comments_count,
            'imageCount' => (int) $event->pictures_count,
            'fileCount' => (int) $event->non_pictures_count,
            ...McpBoardSerializer::author($event->member),
            ...McpBoardSerializer::times($event),
            'reactions' => McpReactionSerializer::chips($reactions),
            'comments' => $comments->map(fn (GroupEventComment $comment): array => McpBoardSerializer::comment($comment, $viewer, $commentReactions[$comment->getKey()] ?? []))->values()->all(),
            'hasMoreComments' => $hasMoreComments,
            // Unchanged when nothing came back, so the caller can hand it straight back.
            'lastEventCommentId' => $comments->isEmpty() ? $after : (int) $comments->last()->getKey(),
        ];
    }

    /**
     * @return array{memberId: int, name: string, isAi: bool, slotId: int|null}
     */
    private static function person(Member $member, ?int $slotId): array
    {
        return ['memberId' => (int) $member->getKey(), 'name' => $member->name, 'isAi' => $member->isAiAccount(), 'slotId' => $slotId];
    }

    /**
     * @param  list<array{id: int, name: string, capacity: int|null, participantCount: int, waitingCount: int}>  $slots
     * @return list<array{slotId: int, name: string, capacity: int|null, participantCount: int, waitingCount: int}>
     */
    private static function slots(array $slots): array
    {
        return array_map(static fn (array $slot): array => ['slotId' => $slot['id'], ...array_diff_key($slot, ['id' => 0])], $slots);
    }

    /**
     * What a tool that made or changed an event answers.
     *
     * @return array<string, mixed>
     */
    public static function arranged(GroupEvent $event): array
    {
        return ['eventId' => (int) $event->getKey(), 'groupId' => (int) $event->group_id, 'title' => $event->name, ...self::arrangements($event), 'slots' => self::slots(EventSlots::overview($event))];
    }

    /** @return array{date: string, startTime: string|null, timezone: string, dateNote: string|null, place: string|null, applicationDeadline: string|null, deadlinePassed: bool, capacity: int|null, waitingList: bool, ended: bool} */
    private static function arrangements(GroupEvent $event): array
    {
        return [
            // Days and a time of day on the site's clock, never instants: an ISO midnight could name another day elsewhere.
            'date' => $event->open_date->format('Y-m-d'),
            'startTime' => $event->open_time,
            'timezone' => config('app.timezone'),
            'dateNote' => self::written($event->open_date_comment),
            'place' => self::written($event->area),
            'applicationDeadline' => $event->application_deadline?->format('Y-m-d'),
            'deadlinePassed' => $event->isExpired(),
            'capacity' => $event->capacity,
            'waitingList' => $event->accepts_waiting,
            'ended' => $event->isClosed(),
        ];
    }

    private static function shortened(?string $text): ?string
    {
        return self::written(BodyRenderer::excerpt((string) $text, BodyFormat::Plain));
    }

    private static function written(?string $text): ?string
    {
        return $text === null || $text === '' ? null : $text;
    }

    /** @return array<string, Type> */
    public static function eventsSchema(JsonSchema $schema): array
    {
        return [
            'events' => $schema->array()->items($schema->object([
                'eventId' => $schema->integer()->required(),
                ...McpBoardSerializer::groupSchema($schema),
                'title' => $schema->string()->required(),
                'excerpt' => $schema->string()->required(),
                ...self::arrangementsSchema($schema),
                'participantCount' => $schema->integer()->required(),
                'participating' => $schema->boolean()->required()->description('Whether you take part.'),
                'waiting' => $schema->boolean()->required()->description('Whether you are on the waiting list of this full event.'),
                'commentCount' => $schema->integer()->required(),
                'hasSlots' => $schema->boolean()->required()->description('Whether it is split into jobs or times with a capacity each, which read-event shows.'),
                'hasPoll' => $schema->boolean()->required()->description('Whether a poll goes with it, which read-event shows.'),
                ...McpBoardSerializer::authorSchema($schema),
                ...McpBoardSerializer::timesSchema($schema),
            ]))->required(),
            'page' => $schema->integer()->required(),
            'hasMore' => $schema->boolean()->required(),
        ];
    }

    public static function detailSchema(JsonSchema $schema): ObjectType
    {
        $person = $schema->object(['memberId' => $schema->integer()->required(), 'name' => $schema->string()->required(), 'isAi' => $schema->boolean()->required(), 'slotId' => $schema->integer()->nullable()->required()]);

        return $schema->object([
            'eventId' => $schema->integer()->required(),
            ...McpBoardSerializer::groupSchema($schema),
            'title' => $schema->string()->required(),
            'body' => $schema->string()->required(),
            'poll' => McpPollSerializer::schema($schema)->nullable()->required(),
            ...self::arrangementsSchema($schema),
            'participantCount' => $schema->integer()->required()->description('Everybody who takes part, those without an account included.'),
            'nonMemberCount' => $schema->integer()->required()->description('How many of them have no account and were signed up by the organizer.'),
            'participating' => $schema->boolean()->required()->description('Whether you take part.'),
            'waitingCount' => $schema->integer()->required()->description('How many wait for a place in this full event, in all its slots.'),
            'waitingPosition' => $schema->integer()->nullable()->required()->description('Your turn on that waiting list, or on that of the slot you wait for, from 1; null when you do not wait.'),
            'slots' => self::slotsSchema($schema),
            'slotId' => $schema->integer()->nullable()->required()->description('The slot you take part in; null also for one who joined before there were slots.'),
            'participants' => $schema->array()->items($person)->required()->description('In the order they joined.'),
            'nonMembers' => $schema->array()->items($schema->object(['name' => $schema->string()->required(), 'slotId' => $schema->integer()->nullable()->required()]))->nullable()->required()->description('Those without an account, by name; null unless you may edit the event, as only its organizers see who they are. Keep the names to the member you act for.'),
            'waitingMembers' => $schema->array()->items($person)->required()->description('Who waits for a place, the next in turn first.'),
            'commentCount' => $schema->integer()->required(),
            'imageCount' => $schema->integer()->required(),
            'fileCount' => $schema->integer()->required(),
            ...McpBoardSerializer::authorSchema($schema),
            ...McpBoardSerializer::timesSchema($schema),
            'reactions' => McpReactionSerializer::schema($schema)->required(),
            'comments' => $schema->array()->items($schema->object(McpBoardSerializer::commentProperties($schema)))->required(),
            'hasMoreComments' => $schema->boolean()->required(),
            'lastEventCommentId' => $schema->integer()->nullable()->required(),
        ]);
    }

    private static function slotsSchema(JsonSchema $schema): Type
    {
        return $schema->array()->items($schema->object([
            'slotId' => $schema->integer()->required(),
            'name' => $schema->string()->required(),
            'capacity' => $schema->integer()->nullable()->required(),
            'participantCount' => $schema->integer()->required(),
            'waitingCount' => $schema->integer()->required(),
        ]))->required()->description('The jobs or times the event is split into, each with a capacity of its own; one takes part in one of them. Empty for most events.');
    }

    public static function arrangedSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'eventId' => $schema->integer()->required(),
            'groupId' => $schema->integer()->required(),
            'title' => $schema->string()->required(),
            ...self::arrangementsSchema($schema),
            'slots' => self::slotsSchema($schema),
        ]);
    }

    /** @return array<string, Type> */
    private static function arrangementsSchema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->required()->description('The day it is held, as YYYY-MM-DD.'),
            'startTime' => $schema->string()->nullable()->required()->description('HH:MM on the clock of timezone; null when none was set, and then dateNote may say it.'),
            'timezone' => $schema->string()->required()->description('The site\'s zone as an IANA name, which date, startTime and applicationDeadline are in.'),
            'dateNote' => $schema->string()->nullable()->required()->description('What was written beside the date; list-events shortens a long one, and a long place.'),
            'place' => $schema->string()->nullable()->required(),
            'applicationDeadline' => $schema->string()->nullable()->required()->description('The last day to join, as YYYY-MM-DD.'),
            'deadlinePassed' => $schema->boolean()->required(),
            'capacity' => $schema->integer()->nullable()->required()->description('How many may take part, null for no limit or where each slot has its own.'),
            'waitingList' => $schema->boolean()->required()->description('Whether members may wait for a place once it, or a slot of it, is full. A list only fills where there is a capacity.'),
            'ended' => $schema->boolean()->required()->description('Whether it is over, as its page says: once its day is.'),
        ];
    }
}
