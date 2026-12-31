<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\Events\PutInCharge;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\GroupMessage;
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
     * @param  GroupMessage|null  $from  the talk message it is made from (AddMessageToTodos, which holds it)
     *
     * @throws ValidationException
     */
    public function __invoke(Member $author, ?TodoList $list, TodoData $data, ?GroupMessage $from = null): Todo
    {
        if (! ($list === null ? GroupTodoAccess::canKeepOwn($author) : GroupTodoAccess::canUse($list->group, $author))) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($author, $list, $data, $from): Todo {
            TodoRules::holdList($list, $author);
            $shared = $list !== null && ! $list->is_plain;
            if ($shared && $data->assigneeId !== null) {
                TodoRules::assertInGroup($data->assigneeId, (int) $list->group_id);
            }
            TodoRules::assertRoom($author, $list);

            $made = Todo::query()->create([
                'todo_list_id' => $list?->getKey(),
                'owner_id' => $list === null ? $author->getKey() : null,
                'member_id' => $author->getKey(),
                'title' => $data->title,
                'note' => $data->note,
                'due_date' => $list === null || $shared ? $data->due : null,
                'assignee_id' => $shared ? $data->assigneeId : null,
                'group_message_id' => $from?->getKey(),
                'is_starred' => $data->starred,
            ]);
            if ($shared) {
                PutInCharge::tell($author, (int) $list->group_id, [$made]);
            }

            return $made;
        }, attempts: 3);
    }
}
