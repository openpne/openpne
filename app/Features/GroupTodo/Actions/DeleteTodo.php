<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Models\Member;
use App\Models\Todo;
use Illuminate\Auth\Access\AuthorizationException;

class DeleteTodo
{
    public function __invoke(Member $actor, Todo $todo): void
    {
        if (! GroupTodoAccess::canUseTodo($todo, $actor)) {
            throw new AuthorizationException;
        }
        $todo->delete();
    }
}
