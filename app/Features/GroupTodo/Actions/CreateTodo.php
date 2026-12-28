<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateTodo
{
    /**
     * @param  TodoList|null  $list  null for one that is the author's own
     *
     * @throws ValidationException
     */
    public function __invoke(Member $author, ?TodoList $list, TodoData $data): Todo
    {
        if (! ($list === null ? GroupTodoAccess::canKeepOwn($author) : GroupTodoAccess::canUse($list->group, $author))) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($author, $list, $data): Todo {
            if ($list !== null) {
                TodoRules::holdGroup((int) $list->group_id);
            }
            $shared = $list !== null && ! $list->is_plain;
            if ($shared && $data->assigneeId !== null) {
                TodoRules::assertInGroup($data->assigneeId, (int) $list->group_id);
            }
            if ($list !== null && ! TodoList::query()->whereKey($list->getKey())->sharedLock()->exists()) {
                throw ValidationException::withMessages(['title' => __('Someone has deleted this list.')]);
            }
            TodoRules::assertRoom($author, $list);

            return Todo::query()->create([
                'todo_list_id' => $list?->getKey(),
                'owner_id' => $list === null ? $author->getKey() : null,
                'member_id' => $author->getKey(),
                'title' => $data->title,
                'note' => $data->note,
                'due_date' => $list === null || $shared ? $data->due : null,
                'assignee_id' => $shared ? $data->assigneeId : null,
            ]);
        }, attempts: 3);
    }
}
