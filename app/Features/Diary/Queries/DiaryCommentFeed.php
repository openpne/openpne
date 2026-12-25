<?php

declare(strict_types=1);

namespace App\Features\Diary\Queries;

use App\Features\Diary\DiaryVisibilityScope;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Support\Stream\SettledFeed;
use Illuminate\Support\Collection;

class DiaryCommentFeed
{
    /** @return array{rows: Collection<int, DiaryComment>, hasMore: bool} */
    public function __invoke(Member $viewer, ?int $after): array
    {
        // Compared as a value and not asked with EXISTS, which MariaDB turns into a join that starts from
        // the diaries: every comment is then read and sorted for each page.
        $diary = Diary::query()->selectRaw('1')->whereColumn('diaries.id', 'diary_comments.diary_id');
        DiaryVisibilityScope::applyFeed($diary, $viewer);

        return SettledFeed::page(
            DiaryComment::query()->where($diary, '=', 1),
            $after,
            with: ['member', 'diary', 'pictureSticker.file'],
            withCount: ['pictures', 'nonPictures'],
        );
    }
}
