<?php

declare(strict_types=1);

namespace App\Features\GroupTodo;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/** What a write is measured against, inside its transaction. */
final class TodoRules
{
    /** Every open one is on the page, so there is an end to them: of a group in all its lists, and of a member's own. */
    public const MOST_OPEN = 500;

    public const MOST_LISTS = 50;

    /**
     * Held by whatever puts somebody in charge, before the to-do's own lock, as leaving a group holds the group's row and
     * then takes the to-dos from who leaves. The actor may have left while this waited.
     *
     * @throws AuthorizationException
     */
    public static function holdGroup(int $groupId, Member $actor): void
    {
        Group::query()->whereKey($groupId)->sharedLock()->first(['id']);
        if (! self::isInGroup((int) $actor->getKey(), $groupId)) {
            throw new AuthorizationException;
        }
    }

    /**
     * Held while something is put on a list: the group, as above, and the list, which another member may be deleting.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public static function holdList(?TodoList $list, Member $actor): void
    {
        if ($list === null) {
            return;
        }
        self::holdGroup((int) $list->group_id, $actor);
        if (! TodoList::query()->whereKey($list->getKey())->sharedLock()->exists()) {
            throw ValidationException::withMessages(['title' => __('Someone has deleted this list.')]);
        }
    }

    /** @throws ValidationException */
    public static function assertInGroup(?int $memberId, int $groupId): void
    {
        if ($memberId !== null && ! self::isInGroup($memberId, $groupId)) {
            throw ValidationException::withMessages(['assignee' => __('This person is not a member of this %community%.')]);
        }
    }

    /** A locking read: in a transaction begun before the wait for the group, a plain one shows MySQL's older state. */
    public static function isInGroup(int $memberId, int $groupId): bool
    {
        return GroupMember::query()->where('group_id', $groupId)->where('member_id', $memberId)->sharedLock()->exists();
    }

    /** @throws ValidationException */
    public static function assertRoom(Member $member, ?TodoList $list, int $more = 1): void
    {
        $open = Todo::query()->whereNull('done_at');
        $open = $list === null
            ? $open->where('owner_id', $member->getKey())
            : $open->whereIn('todo_list_id', TodoList::query()->where('group_id', $list->group_id)->select('id'));
        $now = $open->count();
        if ($more > 0 && $now + $more > self::MOST_OPEN) {
            throw ValidationException::withMessages(['title' => $more === 1
                ? __('There are :max to-dos still to be done here. Mark some as done or delete them first.', ['max' => self::MOST_OPEN])
                : __('Up to :max to-dos can be open here, and :open are. :brought more do not fit.', ['max' => self::MOST_OPEN, 'open' => $now, 'brought' => $more])]);
        }
    }
}
