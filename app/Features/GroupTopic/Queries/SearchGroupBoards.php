<?php

namespace App\Features\GroupTopic\Queries;

use App\Features\Diary\Queries\SearchDiaries;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use App\Support\SearchInputRejected;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Topics or events the viewer may read (GroupTopicAccess::canViewBoard as a query: an open board,
 * or a group they hold a seat in), each keyword term matching the name or the body.
 */
class SearchGroupBoards
{
    public const PER_PAGE = 20;

    /**
     * @param  class-string<GroupTopic|GroupEvent>  $model
     * @return LengthAwarePaginator<int, GroupTopic|GroupEvent>
     *
     * @throws SearchInputRejected
     */
    public function __invoke(Member $viewer, string $model, string $keyword, ?int $groupId = null, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $terms = SearchDiaries::terms($keyword);

        $query = $model::query()
            ->select('id')
            ->where(fn ($q) => $q
                ->whereIn('group_id', Group::query()->where('topic_read_access', TopicReadAccess::Everyone)->select('id'))
                ->orWhereIn('group_id', GroupMember::query()->where('member_id', $viewer->getKey())->select('group_id')))
            ->when($groupId !== null, fn ($q) => $q->where('group_id', $groupId));

        foreach ($terms as $term) {
            $query->where(function ($q) use ($term): void {
                SearchCollation::whereContains($q, 'name', $term);
                SearchCollation::orWhereContains($q, 'body', $term);
            });
        }

        // The ids first and the counts after (docs/internals/ordering.md, "Counts after the cut").
        $page = $query->orderByDesc('bumped_at')->orderByDesc('id')->paginate($perPage)->withQueryString();
        if ($page->isEmpty()) {
            return $page;
        }

        return $page->setCollection($model::query()
            ->whereIn('id', $page->getCollection()->modelKeys())
            ->withCount($model === GroupEvent::class ? ['comments', 'participants'] : ['comments'])
            ->with(['group.image', 'member.avatar.file'])
            ->orderByDesc('bumped_at')
            ->orderByDesc('id')
            ->get());
    }
}
