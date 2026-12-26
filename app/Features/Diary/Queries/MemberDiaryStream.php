<?php

declare(strict_types=1);

namespace App\Features\Diary\Queries;

use App\Features\Diary\ArchivePeriod;
use App\Features\Diary\DiaryVisibilityScope;
use App\Models\Diary;
use App\Models\Member;
use App\Support\SearchInputRejected;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use App\Support\Stream\StreamQuery;

/** What {@see ListDiaries} lists of one member, walked by a cursor in place of numbered pages. */
class MemberDiaryStream
{
    public const PER_PAGE = 20;

    /**
     * @return StreamPage<Diary>
     *
     * @throws SearchInputRejected
     */
    public function __invoke(Member $viewer, Member $owner, ?StreamCursor $before, ?ArchivePeriod $period = null, string $keyword = ''): StreamPage
    {
        $query = Diary::query()->where('member_id', $owner->getKey())
            ->with('member')->withCount(['comments', 'pictures', 'nonPictures']);

        DiaryVisibilityScope::apply($query, $viewer, $owner);
        if ($period !== null) {
            $query->where('created_at', '>=', $period->start)->where('created_at', '<', $period->end);
        }
        SearchDiaries::applyTerms($query, $keyword);

        return StreamQuery::older($query, $before, self::PER_PAGE);
    }
}
