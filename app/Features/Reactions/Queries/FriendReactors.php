<?php

namespace App\Features\Reactions\Queries;

use App\Models\Member;
use App\Support\Feature;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class FriendReactors
{
    /** OpenPNE 3 named this many in a row's line (opLikePlugin like.js, friendViewNumber). */
    public const PER_ITEM = 5;

    /** The member whose friends lead, or null where nobody's do. */
    public static function lensOf(?Member $viewer): ?int
    {
        if ($viewer === null || $viewer->isAiAccount() || ! Feature::Friend->enabled()) {
            return null;
        }

        return (int) $viewer->getKey();
    }

    /**
     * @param  class-string<Model>  $reactable
     * @param  list<int>  $ids
     * @return array<int, list<array{id: int, name: string}>> keyed by content id, oldest reaction first;
     *                                                        content no friend reacted to has no key
     */
    public function __invoke(?Member $viewer, string $reactable, array $ids): array
    {
        $lens = self::lensOf($viewer);
        if ($ids === [] || $lens === null || ! Feature::Reactions->enabled()) {
            return [];
        }

        $pairs = DB::table('reactions')
            ->join('friendships', 'friendships.friend_id', '=', 'reactions.member_id')
            ->where('friendships.member_id', $lens)
            ->where('reactions.reactable_type', (new $reactable)->getMorphClass())
            ->whereIntegerInRaw('reactions.reactable_id', $ids)
            ->groupBy('reactions.reactable_id', 'reactions.member_id')
            ->select('reactions.reactable_id', 'reactions.member_id')
            ->selectRaw('row_number() over (partition by reactions.reactable_id order by min(reactions.created_at), min(reactions.id)) as place');

        $rows = DB::query()->fromSub($pairs, 'ranked')
            ->where('place', '<=', self::PER_ITEM)
            ->orderBy('reactable_id')
            ->orderBy('place')
            ->get();
        if ($rows->isEmpty()) {
            return [];
        }

        // A friend withdrawn between the two reads has no row here and is left out.
        $names = Member::query()->whereIntegerInRaw('id', $rows->pluck('member_id')->unique()->values()->all())->pluck('name', 'id');

        $friends = [];
        foreach ($rows as $row) {
            $name = $names[(int) $row->member_id] ?? null;
            if ($name !== null) {
                $friends[(int) $row->reactable_id][] = ['id' => (int) $row->member_id, 'name' => (string) $name];
            }
        }

        return $friends;
    }

    /** @return list<array{id: int, name: string}> */
    public function of(?Member $viewer, Model $reactable): array
    {
        return $this($viewer, $reactable::class, [(int) $reactable->getKey()])[(int) $reactable->getKey()] ?? [];
    }
}
