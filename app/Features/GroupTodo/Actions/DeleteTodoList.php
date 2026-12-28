<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Models\Member;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;

/** With everything on it. */
class DeleteTodoList
{
    public function __invoke(Member $actor, TodoList $list): void
    {
        if (! GroupTodoAccess::canUse($list->group, $actor)) {
            throw new AuthorizationException;
        }
        $list->delete();
    }
}
