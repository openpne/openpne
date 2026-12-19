<?php

namespace App\Features\Group\Actions;

use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Files\PostImages;
use App\Models\Group;
use App\Models\GroupCover;
use App\Models\Member;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Like every PostImages::compensating() caller, the new bytes are undone only when this call's own transaction fails. */
class SetGroupCover
{
    public function __construct(private readonly PostImages $images) {}

    public function __invoke(Member $actor, Group $group, UploadedFile $upload): GroupCover
    {
        [$cover, $replaced] = $this->images->compensating(function (callable $store) use ($actor, $group, $upload): array {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            // Re-checked under the lock (docs/internals/group-boards.md, "The group row is the lock"); nothing is stored yet.
            if (! GroupMembership::canManage($locked, $actor)) {
                throw new GroupActionException(GroupActionFailure::NotManager);
            }

            $replaced = $locked->cover()->with('file')->first();
            // By primary key: a delete that finds no row would gap-lock the unique index and deadlock two owners' first uploads (MySQL).
            $replaced?->delete();

            $file = $store($upload, 'group', (int) $locked->getKey());
            $cover = $locked->cover()->create(['file_id' => $file->getKey()]);

            return [$cover, $replaced];
        }, 'cover_image');

        // Bytes are irreversible on a backend outside the database; purge them only once the outermost transaction commits.
        DB::afterCommit(fn () => $replaced?->file?->delete());

        return $cover;
    }
}
