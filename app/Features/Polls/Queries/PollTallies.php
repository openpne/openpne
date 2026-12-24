<?php

declare(strict_types=1);

namespace App\Features\Polls\Queries;

use App\Models\Member;
use App\Models\Poll;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Counted in SQL: a poll on a timeline may hold a vote of everyone on the site. */
class PollTallies
{
    /** The faces beside a count. */
    public const FACES = 3;

    /**
     * @param  list<Poll>  $polls
     * @return array<int, PollTally>
     */
    public function __invoke(array $polls, ?Member $viewer): array
    {
        // One poll may hold every member's vote, so what can be asked by the choice is: that index holds all it needs.
        $byOption = DB::table('poll_votes')->whereIntegerInRaw('poll_option_id', $this->optionIds($polls))
            ->groupBy('poll_option_id')->selectRaw('poll_option_id, count(*) as total')->pluck('total', 'poll_option_id');
        // Where one choice is taken, its votes are its voters.
        $multiple = array_filter($polls, static fn (Poll $poll): bool => $poll->is_multiple);
        $voters = $multiple === [] ? collect() : $this->votes($multiple)
            ->groupBy('poll_id')->selectRaw('poll_id, count(distinct member_id) as total')->pluck('total', 'poll_id');
        $mine = $viewer === null ? collect() : $this->votes($polls)->where('member_id', $viewer->getKey())->get(['poll_id', 'poll_option_id'])->groupBy('poll_id');
        $faces = $viewer === null ? [] : $this->faces($polls);

        $tallies = [];
        foreach ($polls as $poll) {
            $id = (int) $poll->getKey();
            $counts = $byOption->only($poll->options->modelKeys())->map(static fn (mixed $total): int => (int) $total);
            $tallies[$id] = new PollTally(
                voters: $poll->is_multiple ? (int) ($voters[$id] ?? 0) : $counts->sum(),
                counts: $counts->all(),
                mine: collect($mine[$id] ?? [])->map(static fn (object $row): int => (int) $row->poll_option_id)->values()->all(),
                faces: $faces[$id] ?? [],
            );
        }

        return $tallies;
    }

    /** @param  array<int, Poll>  $polls */
    private function votes(array $polls): Builder
    {
        return DB::table('poll_votes')->whereIntegerInRaw('poll_id', array_map(static fn (Poll $poll): int => (int) $poll->getKey(), $polls));
    }

    /**
     * @param  list<Poll>  $polls
     * @return array<int, array<int, list<Member>>> by poll and option, in the order they chose
     */
    private function faces(array $polls): array
    {
        $named = array_values(array_filter($polls, static fn (Poll $poll): bool => $poll->shows_names));
        if ($named === []) {
            return [];
        }

        $pollOf = [];
        foreach ($named as $poll) {
            foreach ($poll->options as $option) {
                $pollOf[(int) $option->getKey()] = (int) $poll->getKey();
            }
        }

        $rows = DB::query()
            ->fromSub(
                DB::table('poll_votes')
                    ->whereIntegerInRaw('poll_option_id', array_keys($pollOf))
                    ->selectRaw('id, poll_option_id, member_id, row_number() over (partition by poll_option_id order by id desc) as place'),
                'latest',
            )
            ->where('place', '<=', self::FACES)
            ->orderBy('id')
            ->get();
        $members = Member::query()->with('avatar.file')->findMany($rows->pluck('member_id')->unique()->all())->keyBy('id');

        $faces = [];
        foreach ($rows as $row) {
            // A withdrawal may commit between the two reads.
            if (($member = $members->get($row->member_id)) !== null) {
                $faces[$pollOf[(int) $row->poll_option_id]][(int) $row->poll_option_id][] = $member;
            }
        }

        return $faces;
    }

    /**
     * @param  list<Poll>  $polls
     * @return list<int>
     */
    private function optionIds(array $polls): array
    {
        return array_merge(...array_map(static fn (Poll $poll): array => array_map(intval(...), $poll->options->modelKeys()), $polls));
    }
}
