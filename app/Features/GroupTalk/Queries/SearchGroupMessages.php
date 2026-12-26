<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Queries;

use App\Features\Search\Data\SearchPage;
use App\Features\Search\Queries\SearchWindow;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Support\Database\SearchCollation;
use App\Support\Stream\StreamCursor;
use Illuminate\Database\Eloquent\Builder;

/**
 * The messages of one group's talk that hold every term. Like the conversation, it applies no per-row
 * filter: the caller has already asked who may read the group's talk.
 */
class SearchGroupMessages
{
    public const PER_PAGE = 20;

    /** How many messages one request reads, found or not (docs/internals/search.md, "One window per request"). */
    public const WINDOW = 50_000;

    /**
     * @param  non-empty-list<string>  $terms  as SearchDiaries::terms() splits them
     * @return SearchPage<GroupMessage>
     */
    public function __invoke(Group $group, array $terms, ?StreamCursor $before = null, int $window = self::WINDOW, int $perPage = self::PER_PAGE): SearchPage
    {
        $page = SearchWindow::read(
            GroupMessage::query()->where('group_id', $group->getKey()),
            'group_messages_group_id_created_at_id_member_id_index',
            'created_at',
            $before,
            $window,
            $perPage,
            function (Builder $query) use ($terms): void {
                foreach ($terms as $term) {
                    SearchCollation::whereContains($query, 'body', $term);
                }
            },
        );

        return SearchWindow::hydrate($page, GroupMessage::query()->with(['author.avatar.file', 'importedAuthor']));
    }
}
