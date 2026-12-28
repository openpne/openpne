<?php

namespace App\Features\Reactions\Queries;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\Concerns\HasReactions;
use App\Models\Member;
use App\Models\Reaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class Reactors
{
    /** Past this the dialog has the exact count and no more names. */
    public const PER_EMOJI = 100;

    public function __construct(private readonly ReactionAggregates $aggregates) {}

    /**
     * @param  Model&HasReactions  $reactable
     * @return list<array{emoji: string, count: int, members: list<array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}>}>
     */
    public function __invoke(?Member $viewer, Model $reactable): array
    {
        $lens = FriendReactors::lensOf($viewer);

        return array_map(fn (array $chip): array => [
            ...Arr::except($chip, 'mine'),
            'members' => $this->members($reactable, $chip['emoji'], $lens),
        ], $this->aggregates->of($viewer, $reactable));
    }

    /**
     * A row whose member is null is dropped rather than rendered: the withdrawal that cascades the
     * reaction away can commit between the count and this read.
     *
     * @param  Model&HasReactions  $reactable
     * @return list<array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}>
     */
    private function members(Model $reactable, string $emoji, ?int $lens): array
    {
        return $reactable->reactions()
            ->where('emoji', $emoji)
            ->reorder()
            // Friends first, so the cap keeps them.
            ->when($lens !== null, fn (Builder $query) => $query
                ->orderByRaw('case when exists (select 1 from friendships where friendships.member_id = ? and friendships.friend_id = reactions.member_id) then 0 else 1 end', [$lens]))
            ->orderBy('created_at')
            ->orderBy('id')
            ->with('member.avatar.file')
            ->limit(self::PER_EMOJI)
            ->get()
            ->map(fn (Reaction $reaction): ?Member => $reaction->member)
            ->filter()
            ->map(fn (Member $member): array => MemberRefSerializer::ref($member))
            ->values()
            ->all();
    }
}
