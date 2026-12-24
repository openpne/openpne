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
     * @return array<int, list<array{id: int, name: string}>> keyed by content id, the latest reaction
     *                                                        first as OpenPNE 3 ordered them; content no
     *                                                        friend reacted to has no key
     */
    public function __invoke(?Member $viewer, string $reactable, array $ids): array
    {
        $lens = self::lensOf($viewer);
        if ($ids === [] || $lens === null || ! Feature::Reactions->enabled()) {
            return [];
        }

        // The friendship is tested in HAVING rather than joined: a join lets MySQL and MariaDB start from
        // the friends and read every reaction they ever made, where this reads only the page's rows.
        // IN rather than a correlated EXISTS, in which MariaDB before 10.11.9, and 11.4 before 11.4.3, reads
        // another group's member_id, naming a stranger and leaving a friend out.
        $pairs = DB::table('reactions')
            ->where('reactions.reactable_type', (new $reactable)->getMorphClass())
            ->whereIntegerInRaw('reactions.reactable_id', $ids)
            ->groupBy('reactions.reactable_id', 'reactions.member_id')
            ->havingRaw('reactions.member_id in (select friendships.friend_id from friendships where friendships.member_id = ?)', [$lens])
            ->select('reactions.reactable_id', 'reactions.member_id')
            ->selectRaw('row_number() over (partition by reactions.reactable_id order by max(reactions.created_at) desc, max(reactions.id) desc) as place');

        $rows = DB::query()->fromSub($pairs, 'ranked')
            ->join('members', 'members.id', '=', 'ranked.member_id')
            ->where('ranked.place', '<=', self::PER_ITEM)
            ->orderBy('ranked.reactable_id')
            ->orderBy('ranked.place')
            ->select('ranked.reactable_id', 'ranked.member_id', 'members.name')
            ->get();

        $friends = [];
        foreach ($rows as $row) {
            $friends[(int) $row->reactable_id][] = ['id' => (int) $row->member_id, 'name' => (string) $row->name];
        }

        return $friends;
    }

    /** @return list<array{id: int, name: string}> */
    public function of(?Member $viewer, Model $reactable): array
    {
        return $this($viewer, $reactable::class, [(int) $reactable->getKey()])[(int) $reactable->getKey()] ?? [];
    }
}
