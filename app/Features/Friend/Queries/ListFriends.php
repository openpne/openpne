<?php

namespace App\Features\Friend\Queries;

use App\Features\Block\BlockLookup;
use App\Models\Member;
use App\Support\Database\CountAfterCut;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

class ListFriends
{
    /** @return LengthAwarePaginator<int, Member> */
    public function __invoke(Member $viewer, Member $owner, int $perPage = 20): LengthAwarePaginator
    {
        // Without withQueryString(), page 2 of another member's list silently becomes the viewer's own.
        $page = $this->query($viewer, $owner)->paginate($perPage)->withQueryString();
        // SQLite counts every friend of the owner before it sorts them.
        CountAfterCut::load($page->getCollection(), 'friendships');

        return $page;
    }

    /**
     * Unpaginated, so a gadget on a paged page does not read that page's `?page=`.
     *
     * @return Collection<int, Member>
     */
    public function take(Member $viewer, Member $owner, int $limit): Collection
    {
        return CountAfterCut::load($this->query($viewer, $owner)->limit($limit)->get(), 'friendships');
    }

    public function count(Member $viewer, Member $owner): int
    {
        // The friendships alone: joined to the members, each friend's row would be read.
        return $this->hidden($viewer, $owner) ? 0 : $owner->friendships()->newPivotQuery()->count();
    }

    /** @return BelongsToMany<Member, Member> */
    private function query(Member $viewer, Member $owner): BelongsToMany
    {
        // Both keys are the pivot's, so the sort finishes on `friendships` before the member join.
        $query = $owner->friendships()->with('avatar.file')
            ->orderByPivot('created_at', 'desc')
            ->orderByPivot('friend_id', 'desc');

        if ($this->hidden($viewer, $owner)) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    private function hidden(Member $viewer, Member $owner): bool
    {
        return ! $viewer->is($owner) && BlockLookup::ownerBlocksViewer($owner, $viewer);
    }
}
