<?php

declare(strict_types=1);

namespace App\Features\Diary\Queries;

use App\Features\Diary\DiaryVisibilityScope;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Support\Stream\SettledFeed;
use Illuminate\Support\Collection;

/** Comments on the entries of the cross-author feed tier, across every author. */
class DiaryCommentFeed
{
    /** @return array{rows: Collection<int, DiaryComment>, hasMore: bool} */
    public function __invoke(Member $viewer, ?int $after): array
    {
        return SettledFeed::page(
            DiaryComment::query()
                ->whereHas('diary', fn ($diary) => DiaryVisibilityScope::applyFeed($diary, $viewer))
                ->with(['member', 'diary'])
                ->withCount(['pictures', 'nonPictures']),
            $after,
        );
    }
}
