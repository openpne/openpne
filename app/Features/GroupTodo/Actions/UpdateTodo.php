<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\Events\PutInCharge;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateTodo
{
    /**
     * @param  TodoData|Closure(Todo): TodoData  $data  the whole form, or, for a change of a part of it, what makes the whole
     *                                                  from the to-do as it is under the lock
     * @return Todo|null as it now stands, or null where somebody has deleted it
     *
     * @throws ValidationException
     */
    public function __invoke(Member $actor, Todo $todo, TodoData|Closure $data): ?Todo
    {
        if (! GroupTodoAccess::canUseTodo($todo, $actor)) {
            throw new AuthorizationException;
        }
        $groupId = $todo->list === null ? null : (int) $todo->list->group_id;

        return DB::transaction(function () use ($actor, $todo, $data, $groupId): ?Todo {
            if ($groupId !== null) {
                TodoRules::holdGroup($groupId, $actor);
            }
            $now = Todo::query()->lockForUpdate()->find($todo->getKey());
            if ($now === null) {
                return null;
            }
            $sent = $data instanceof Closure ? $data($now) : $data;
            $now->fill(['title' => $sent->title, 'note' => $sent->note, 'is_starred' => $sent->starred]);

            if ($groupId === null) {
                $now->due_date = $sent->due;
            } else {
                $list = TodoList::query()->where('group_id', $groupId)->sharedLock()->find($sent->listId ?? $now->todo_list_id)
                    ?? throw ValidationException::withMessages(['list' => __('Someone has deleted this list.')]);
                $now->todo_list_id = $list->getKey();
                if ($now->isDirty('todo_list_id')) {
                    // Its place was among the others of the list it leaves.
                    $now->position = 0;
                }
                // A plain list shows neither, so its form sends neither: what is there comes back with a move to another list.
                if (! $list->is_plain) {
                    // Whoever left meanwhile is not a reason to refuse the rest of the form.
                    if ($sent->assigneeId !== ($now->assignee_id === null ? null : (int) $now->assignee_id)) {
                        TodoRules::assertInGroup($sent->assigneeId, $groupId);
                    }
                    $now->fill(['due_date' => $sent->due, 'assignee_id' => $sent->assigneeId]);
                }
            }
            $now->save();
            if ($groupId !== null && $now->wasChanged('assignee_id')) {
                PutInCharge::tell($actor, $groupId, [$now]);
            }

            return $now;
        }, attempts: 3);
    }
}
