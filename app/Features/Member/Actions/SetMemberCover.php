<?php

namespace App\Features\Member\Actions;

use App\Files\PostImages;
use App\Models\Member;
use App\Models\MemberCover;
use Illuminate\Http\UploadedFile;

/** The member row lock serializes concurrent replaces on the unique `member_covers.member_id`. */
class SetMemberCover
{
    public function __construct(private readonly PostImages $images) {}

    public function __invoke(Member $member, UploadedFile $upload): MemberCover
    {
        [$cover, $replaced] = $this->images->compensating(function (callable $store) use ($member, $upload): array {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            $replaced = $locked->cover()->with('file')->first();
            $locked->cover()->delete();

            $file = $store($upload, 'member', (int) $locked->getKey());
            $cover = $locked->cover()->create(['file_id' => $file->getKey()]);

            return [$cover, $replaced];
        }, 'cover_image');

        // Bytes are irreversible on a backend outside the database; purge only now the new cover is committed.
        $replaced?->file?->delete();

        return $cover;
    }
}
