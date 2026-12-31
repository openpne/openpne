<?php

namespace App\Features\Diary\Queries;

use App\Features\Post\PostAccess;
use App\Models\Diary;
use App\Models\Member;

class ShowDiary
{
    public function __invoke(?Member $viewer, int $diaryId): ?Diary
    {
        $diary = Diary::with(['member.avatar.file', 'images.file', 'linkCard.image', 'linkCards.image'])->find($diaryId);

        if ($diary === null) {
            return null;
        }

        return PostAccess::canView($viewer, $diary) ? $diary : null;
    }
}
