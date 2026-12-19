<?php

namespace App\Features\Member\Actions;

use App\Models\Member;
use Illuminate\Support\Facades\DB;

class RemoveMemberCover
{
    public function __invoke(Member $member): void
    {
        $removed = DB::transaction(function () use ($member) {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            $removed = $locked->cover()->with('file')->first();
            $locked->cover()->delete();

            return $removed;
        });

        // Bytes are irreversible on a backend outside the database; purge only now the delete is committed.
        $removed?->file?->delete();
    }
}
