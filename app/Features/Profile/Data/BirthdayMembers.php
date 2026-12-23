<?php

declare(strict_types=1);

namespace App\Features\Profile\Data;

use App\Models\Member;
use Illuminate\Support\Collection;

final readonly class BirthdayMembers
{
    /**
     * @param  Collection<int, Member>  $members  `avatar.file` eager-loaded
     * @param  int  $more  how many the viewer may know of beyond these
     */
    public function __construct(
        public Collection $members,
        public int $more,
    ) {}
}
