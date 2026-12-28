<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Member;
use App\Models\Todo;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The state is said and not turned round, so that two members ticking at once do not undo each other. */
class MarkTodoDone
{
    /**
     * @return Todo|null as it now stands, or null where somebody has deleted it
     *
     * @throws ValidationException
     */
    public function __invoke(Member $actor, Todo $todo, bool $done): ?Todo
    {
        if (! GroupTodoAccess::canUseTodo($todo, $actor)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($actor, $todo, $done): ?Todo {
            if (! $done && $todo->list !== null) {
                TodoRules::holdGroup((int) $todo->list->group_id);
            }
            $now = Todo::query()->lockForUpdate()->find($todo->getKey());
            // Who was first stays the one who did it.
            if ($now === null || ($now->done_at !== null) === $done) {
                return $now;
            }
            if (! $done) {
                TodoRules::assertRoom($actor, $now->list);
                // Who has left since kept what was done, and cannot be left in charge of it.
                if ($now->assignee_id !== null && ! TodoRules::isInGroup((int) $now->assignee_id, (int) $now->list->group_id)) {
                    $now->assignee_id = null;
                }
            }
            $now->update(['done_at' => $done ? now() : null, 'done_by_id' => $done ? $actor->getKey() : null]);

            return $now;
        }, attempts: 3);
    }
}
