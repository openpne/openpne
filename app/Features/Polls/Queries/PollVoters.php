<?php

declare(strict_types=1);

namespace App\Features\Polls\Queries;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\Member;
use App\Models\Poll;
use App\Models\PollOption;

class PollVoters
{
    /** Past this an option has its exact count and no more names, as reactions do. */
    public const PER_OPTION = 100;

    /**
     * The caller has asked whether the poll shows names, and whether this reader sees it.
     *
     * @return list<array{id: int, label: string, members: list<array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}>}>
     */
    public function __invoke(Poll $poll): array
    {
        return $poll->options->map(fn (PollOption $option): array => [
            'id' => (int) $option->getKey(),
            'label' => $option->label,
            'members' => Member::query()
                ->join('poll_votes', 'poll_votes.member_id', '=', 'members.id')
                ->where('poll_votes.poll_option_id', $option->getKey())
                ->orderBy('poll_votes.id')
                ->with('avatar.file')
                ->limit(self::PER_OPTION)
                ->get('members.*')
                ->map(fn (Member $member): array => MemberRefSerializer::ref($member))
                ->values()
                ->all(),
        ])->values()->all();
    }
}
