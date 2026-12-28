<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Member;
use App\Models\Todo;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

class DeleteTodo
{
    public function __invoke(Member $actor, Todo $todo): void
    {
        if (! GroupTodoAccess::canUseTodo($todo, $actor)) {
            throw new AuthorizationException;
        }
        DB::transaction(function () use ($actor, $todo): void {
            if ($todo->list !== null) {
                TodoRules::holdGroup((int) $todo->list->group_id, $actor);
            }
            $todo->delete();
        }, attempts: 3);
    }
}
