<?php

namespace App\Features\Member\Actions;

use App\Models\File;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

class RemoveMemberCover
{
    public function __invoke(Member $member): void
    {
        $removed = DB::transaction(function () use ($member) {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            $removed = $locked->cover()->with('file')->first();
            File::disown($removed?->file);
            $removed?->delete();

            return $removed;
        });

        // Bytes are irreversible on a backend outside the database; purge them only once the outermost transaction commits.
        DB::afterCommit(fn () => $removed?->file?->delete());
    }
}
