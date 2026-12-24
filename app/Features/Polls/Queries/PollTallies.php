<?php

declare(strict_types=1);

namespace App\Features\Polls\Queries;

use App\Models\Member;
use App\Models\Poll;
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
        $ids = array_map(static fn (Poll $poll): int => (int) $poll->getKey(), $polls);
        $votes = static fn () => DB::table('poll_votes')->whereIntegerInRaw('poll_id', $ids);

        $counts = $votes()->groupBy('poll_id', 'poll_option_id')->selectRaw('poll_id, poll_option_id, count(*) as total')->get()->groupBy('poll_id');
        $voters = $votes()->groupBy('poll_id')->selectRaw('poll_id, count(distinct member_id) as total')->pluck('total', 'poll_id');
        $mine = $viewer === null ? collect() : $votes()->where('member_id', $viewer->getKey())->get(['poll_id', 'poll_option_id'])->groupBy('poll_id');
        $faces = $viewer === null ? [] : $this->faces($polls);

        $tallies = [];
        foreach ($polls as $poll) {
            $id = (int) $poll->getKey();
            $tallies[$id] = new PollTally(
                voters: (int) ($voters[$id] ?? 0),
                counts: collect($counts[$id] ?? [])->mapWithKeys(static fn (object $row): array => [(int) $row->poll_option_id => (int) $row->total])->all(),
                mine: collect($mine[$id] ?? [])->map(static fn (object $row): int => (int) $row->poll_option_id)->values()->all(),
                faces: $faces[$id] ?? [],
            );
        }

        return $tallies;
    }

    /**
     * @param  list<Poll>  $polls
     * @return array<int, array<int, list<Member>>> by poll and option, in the order they chose
     */
    private function faces(array $polls): array
    {
        $named = array_values(array_map(static fn (Poll $poll): int => (int) $poll->getKey(), array_filter($polls, static fn (Poll $poll): bool => $poll->shows_names)));
        if ($named === []) {
            return [];
        }

        $rows = DB::query()
            ->fromSub(
                DB::table('poll_votes')
                    ->whereIntegerInRaw('poll_id', $named)
                    ->selectRaw('id, poll_id, poll_option_id, member_id, row_number() over (partition by poll_option_id order by id desc) as place'),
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
                $faces[(int) $row->poll_id][(int) $row->poll_option_id][] = $member;
            }
        }

        return $faces;
    }
}
