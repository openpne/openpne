<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Group;
use App\Models\Member;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Makes a list of a group, or changes one. */
class SaveTodoList
{
    /**
     * @param  TodoList|null  $list  null for a new one
     * @param  string|null  $name  null leaves it as it is, and so does null for the plain one
     *
     * @throws ValidationException
     */
    public function __invoke(Member $actor, Group $group, ?TodoList $list, ?string $name, ?bool $plain): TodoList
    {
        if (! GroupTodoAccess::canUse($group, $actor)) {
            throw new AuthorizationException;
        }
        if ($list === null && $group->todoLists()->count() >= TodoRules::MOST_LISTS) {
            throw ValidationException::withMessages(['name' => __('There are :max lists already. Delete one first.', ['max' => TodoRules::MOST_LISTS])]);
        }
        // A new one goes to the end.
        $list ??= $group->todoLists()->make(['position' => (int) $group->todoLists()->max('position') + 1]);
        $list->fill(array_filter(['name' => $name, 'is_plain' => $plain], static fn (string|bool|null $sent): bool => $sent !== null));
        DB::transaction(static fn (): bool => $list->save());

        return $list;
    }

    /**
     * The one used where none was picked. A group that has none yet is not sent away to make one first. The caller holds
     * the group's row, or two at once would make two.
     *
     * @throws ValidationException
     */
    public function usual(Member $actor, Group $group): TodoList
    {
        return $group->todoLists()->where('is_plain', false)->orderBy('position')->orderBy('id')->first() ?? $this($actor, $group, null, __('To-dos'), false);
    }
}
