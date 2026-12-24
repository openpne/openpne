<?php

declare(strict_types=1);

namespace App\Features\Stickers\Actions;

use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\GroupMembership;
use App\Features\Stickers\PictureSticker;
use App\Files\PostImages;
use App\Models\Group;
use App\Models\Member;
use App\Models\Sticker;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

class RegisterGroupSticker
{
    public function __construct(private readonly PostImages $images) {}

    /**
     * @throws GroupActionException
     * @throws ValidationException when the group already has as many as it may
     */
    public function __invoke(Member $actor, Group $group, string $name, UploadedFile $upload): Sticker
    {
        return $this->images->compensating(function (callable $store) use ($actor, $group, $name, $upload): Sticker {
            $locked = Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();

            // Both asked under the lock (docs/internals/group-boards.md, "The group row is the lock"); nothing is stored yet.
            if (! GroupMembership::canManage($locked, $actor)) {
                throw new GroupActionException(GroupActionFailure::NotManager);
            }
            $registered = Sticker::query()->where('group_id', $locked->getKey());
            if ($registered->count() >= PictureSticker::MAX_PER_GROUP) {
                throw ValidationException::withMessages(['image' => __('Up to :max stickers can be registered. Delete one to add another.', ['max' => PictureSticker::MAX_PER_GROUP])]);
            }

            $sticker = Sticker::create([
                'group_id' => $locked->getKey(),
                'name' => $name,
                'sort_order' => (int) $registered->max('sort_order') + 10,
            ]);
            $sticker->update(['file_id' => $store($upload, 'sticker', (int) $sticker->getKey())->getKey()]);

            return $sticker;
        }, 'image');
    }
}
