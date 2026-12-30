<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Member;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** With everything on it. */
class DeleteTodoList
{
    public function __invoke(Member $actor, TodoList $list): void
    {
        if (! GroupTodoAccess::canUse($list->group, $actor)) {
            throw new AuthorizationException;
        }
        // The group first, as whoever leaves it holds it while their to-dos are given back.
        DB::transaction(function () use ($actor, $list): void {
            TodoRules::holdGroup((int) $list->group_id, $actor);
            $list->delete();
        }, attempts: 3);
    }
}
