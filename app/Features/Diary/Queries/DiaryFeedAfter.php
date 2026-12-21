<?php

declare(strict_types=1);

namespace App\Features\Diary\Queries;

use App\Features\Diary\DiaryVisibilityScope;
use App\Models\Diary;
use App\Models\Member;
use App\Support\Stream\SettledFeed;
use Illuminate\Support\Collection;

/** The tier of {@see ListRecentDiaries}, walked by id past a position (docs/internals/mcp.md, "New comments"). */
class DiaryFeedAfter
{
    /** @return array{rows: Collection<int, Diary>, hasMore: bool} */
    public function __invoke(Member $viewer, int $after): array
    {
        return SettledFeed::page(
            Diary::query()->where(fn ($diary) => DiaryVisibilityScope::applyFeed($diary, $viewer)),
            $after,
            with: ['member.avatar.file'],
            withCount: ['comments', 'pictures', 'nonPictures'],
        );
    }
}
