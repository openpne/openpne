<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Member;
use App\Models\Todo;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** The member takes on what nobody has. */
class TakeTodo
{
    /** @return Todo|null as it now stands, which is another member's where they were first, or null where it has been deleted */
    public function __invoke(Member $actor, Todo $todo): ?Todo
    {
        if ($todo->list === null || ! GroupTodoAccess::canUseTodo($todo, $actor)) {
            throw new AuthorizationException;
        }
        $groupId = (int) $todo->list->group_id;

        return DB::transaction(function () use ($actor, $todo, $groupId): ?Todo {
            TodoRules::holdGroup($groupId, $actor);
            TodoRules::assertInGroup((int) $actor->getKey(), $groupId);
            $now = Todo::query()->lockForUpdate()->find($todo->getKey());
            if ($now !== null && $now->assignee_id === null) {
                $now->update(['assignee_id' => $actor->getKey()]);
            }

            return $now;
        }, attempts: 3);
    }
}
