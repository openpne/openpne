<?php

namespace App\Features\Member\Actions;

use App\Files\PostImages;
use App\Models\File;
use App\Models\Member;
use App\Models\MemberImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The row lock serializes concurrent replaces, so a double submit cannot collide on the unique
 * `member_images.member_id`. The replaced row is read by query, not through the cached relation,
 * so its File is never missed.
 */
class SetAvatar
{
    public function __construct(private readonly PostImages $images) {}

    public function __invoke(Member $member, UploadedFile $upload): MemberImage
    {
        [$image, $replaced] = $this->images->compensating(function (callable $store) use ($member, $upload): array {
            Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            $replaced = $member->avatar()->with('file')->first();
            File::disown($replaced?->file);
            // By primary key: a delete that finds no row would gap-lock the unique index and deadlock two members' first uploads (MySQL).
            $replaced?->delete();

            $file = $store($upload, 'member', (int) $member->getKey());
            $image = $member->avatar()->create(['file_id' => $file->getKey()]);

            return [$image, $replaced];
        });

        // Bytes are irreversible on a backend outside the database; purge them only once the outermost transaction commits.
        DB::afterCommit(fn () => $replaced?->file?->delete());

        return $image;
    }
}
