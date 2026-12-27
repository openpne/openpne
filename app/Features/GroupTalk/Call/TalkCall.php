<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Call;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Live\LiveHub;
use App\Models\Group;
use App\Models\Member;
use App\Models\TalkCallPerson;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The call of one group's talk. The server knows who is in it and carries what their browsers need to find each
 * other; the voices never pass here (docs/internals/talk-calls.md).
 */
final class TalkCall
{
    /** Each browser sends its voice to every other, so a line and a phone bear only a few. */
    public const MOST_PEOPLE = 4;

    /** Without a word for this long, a browser is gone: closed, out of battery, or off the network. */
    public const GONE_SECONDS = 30;

    /** @return Collection<int, TalkCallPerson> those in the call now, in the order they came */
    public static function people(Group $group): Collection
    {
        return self::present($group)->with('member.avatar.file')->orderBy('id')->get();
    }

    /**
     * Membership is asked again each time, so a member who is removed from the group leaves the call too: the others
     * let go of a person who is not on this list.
     *
     * @return Builder<TalkCallPerson>
     */
    private static function present(Group $group): Builder
    {
        return TalkCallPerson::query()
            ->where('group_id', $group->getKey())
            ->where('seen_at', '>', now()->subSeconds(self::GONE_SECONDS))
            ->whereExists(fn ($member) => $member->from('group_members')
                ->whereColumn('group_members.group_id', 'talk_call_people.group_id')
                ->whereColumn('group_members.member_id', 'talk_call_people.member_id'));
    }

    /** @return array{TalkCallPerson, bool}|null the new person and whether they are the first; null when the call is full */
    public static function join(Group $group, Member $member): ?array
    {
        $joined = DB::transaction(function () use ($group, $member): ?array {
            DB::table('groups')->where('id', $group->getKey())->lockForUpdate()->value('id');
            $others = self::present($group)->where('member_id', '!=', $member->getKey())->count();
            if ($others >= self::MOST_PEOPLE) {
                return null;
            }
            // Their other device, or a call of another group, ends with this. What nobody ended goes here too, as a site may have no cron.
            TalkCallPerson::query()->where('member_id', $member->getKey())
                ->orWhere(fn ($gone) => $gone->where('group_id', $group->getKey())->where('seen_at', '<=', now()->subSeconds(self::GONE_SECONDS)))
                ->delete();

            return [TalkCallPerson::create(['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'seen_at' => now()]), $others === 0];
        }, attempts: 3);
        if ($joined !== null) {
            LiveHub::changed(LiveHub::room((int) $group->getKey()));
        }

        return $joined;
    }

    public static function leave(TalkCallPerson $person): void
    {
        $others = TalkCallPerson::query()->where('group_id', $person->group_id)->whereKeyNot($person->getKey())->pluck('id');
        $person->delete();
        LiveHub::changed(LiveHub::room($person->group_id));
        $others->each(fn (int $id) => LiveHub::changed(self::topic($id)));
    }

    /**
     * Marks the person as there, takes away what they have read, and leaves what they say for the others. A signal to
     * somebody who is not in this call goes nowhere.
     *
     * @param  list<array{to: int, body: string}>  $signals
     */
    public static function say(TalkCallPerson $person, int $read, array $signals): void
    {
        DB::table('talk_call_signals')->where('to_id', $person->getKey())->where('id', '<=', $read)->delete();
        $person->update(['seen_at' => now()]);
        if ($signals === []) {
            return;
        }

        $there = TalkCallPerson::query()->where('group_id', $person->group_id)->whereKeyNot($person->getKey())
            ->whereKey(array_column($signals, 'to'))->pluck('id')->all();
        $signals = array_filter($signals, fn (array $signal): bool => in_array($signal['to'], $there, true));
        DB::table('talk_call_signals')->insert(array_map(fn (array $signal): array => [
            'from_id' => $person->getKey(),
            'to_id' => $signal['to'],
            'body' => $signal['body'],
            'created_at' => now()->utc(),
        ], array_values($signals)));
        foreach (array_unique(array_column($signals, 'to')) as $id) {
            LiveHub::changed(self::topic($id));
        }
    }

    /** @return list<array{id: int, from: int, body: string}> */
    public static function heard(TalkCallPerson $person): array
    {
        return DB::table('talk_call_signals')->where('to_id', $person->getKey())->orderBy('id')->get(['id', 'from_id', 'body'])
            ->map(fn (object $signal): array => ['id' => (int) $signal->id, 'from' => (int) $signal->from_id, 'body' => $signal->body])->all();
    }

    /** One for each person rather than for the call, as the hub holds a topic's second word back. */
    public static function topic(int $personId): string
    {
        return "call/{$personId}";
    }

    /** @return list<array{person: int, member: array<string, mixed>}> */
    public static function serialize(Group $group): array
    {
        return self::people($group)
            ->map(fn (TalkCallPerson $person): array => ['person' => $person->id, 'member' => MemberRefSerializer::ref($person->member)])->all();
    }

    /** What the talk's page shows of its call; null where the member is offered none. */
    public static function forPage(Group $group, bool $isMember): ?array
    {
        return CallSettings::enabled() && $isMember ? self::serialize($group) : null;
    }
}
