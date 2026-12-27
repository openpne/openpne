<?php

declare(strict_types=1);

namespace App\Mcp\Card;

use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\Polls\PollHost;
use App\Http\Middleware\SetLocale;
use App\Mcp\McpAbilities;
use App\Mcp\Tools\McpTool;
use App\Mcp\Tools\SetEventParticipationTool;
use App\Mcp\Tools\VoteInPollTool;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Models\Poll;
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * What the card needs beside the answer it draws, sent in `_meta`, which is not for the model: where the caller may
 * press. The tools decide again when a press comes.
 */
final class CardNote
{
    /** The prefix is a domain read backwards, as the protocol wants it. */
    public const KEY = 'jp.openpne/card';

    /**
     * @param  Collection<int, Poll>  $polls  each read with its post, and the member's to see
     * @return array<string, array<string, mixed>>
     */
    public static function forPolls(Member $member, Collection $polls): array
    {
        if (! self::offers($member, VoteInPollTool::class)) {
            return self::note($member, ['votes' => []]);
        }
        app(ViewerRelations::class)->warmRoles($member, $polls->map(static fn (Poll $poll): ?int => PollHost::group($poll->pollable)?->getKey())->filter()->unique()->values()->all());

        return self::note($member, ['votes' => self::ids($polls->filter(static fn (Poll $poll): bool => PollHost::canVoteWhereSeen($poll, $member)))]);
    }

    /**
     * @param  Collection<int, GroupEvent>  $events  with `group` loaded
     * @return array<string, array<string, mixed>>
     */
    public static function forEvents(Member $member, Collection $events): array
    {
        return self::note($member, ['joins' => self::joinable($member, $events)]);
    }

    /** @return array<string, array<string, mixed>> */
    public static function forEvent(Member $member, GroupEvent $event): array
    {
        return self::note($member, [
            'joins' => self::joinable($member, collect([$event])),
            'waitingSlotId' => $event->slots->isEmpty() ? null : EventWaitingList::everyoneOf($event)->where('member_id', $member->getKey())->first()?->group_event_slot_id,
        ]);
    }

    /**
     * @param  Collection<int, GroupEvent>  $events
     * @return list<int>
     */
    private static function joinable(Member $member, Collection $events): array
    {
        if (! self::offers($member, SetEventParticipationTool::class)) {
            return [];
        }
        app(ViewerRelations::class)->warmRoles($member, $events->pluck('group_id')->unique()->values()->all());

        return self::ids($events->filter(static fn (GroupEvent $event): bool => GroupEventAccess::canParticipate($event, $member)));
    }

    /**
     * @param  Collection<int, covariant Model>  $rows
     * @return list<int>
     */
    private static function ids(Collection $rows): array
    {
        return $rows->map(static fn (Model $row): int => (int) $row->getKey())->values()->all();
    }

    /** @param  class-string<McpTool>  $tool */
    private static function offers(Member $member, string $tool): bool
    {
        return $member->tokenCan(McpAbilities::WRITE) && app($tool)->shouldRegister();
    }

    /**
     * @param  array<string, mixed>  $may
     * @return array<string, array<string, mixed>>
     */
    private static function note(Member $member, array $may): array
    {
        return [self::KEY => [
            'site' => url('/'),
            'locale' => in_array($member->locale, SetLocale::SUPPORTED_LOCALES, true) ? $member->locale : app()->getLocale(),
            'timezone' => config('app.timezone'),
            // A client that opens an old conversation draws the answer of that day.
            'at' => now()->toIso8601String(),
            ...$may,
        ]];
    }
}
