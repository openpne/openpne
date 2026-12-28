<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Models\Group;
use App\Models\Todo;
use App\Models\TodoList;

/** What members who leave a group had taken on there is open to the others again. What they have done stays theirs. */
class ReleaseTodos
{
    /**
     * The caller holds the group row's lock.
     *
     * @param  list<int>  $memberIds
     */
    public function __invoke(Group $locked, array $memberIds): void
    {
        Todo::query()
            ->whereIntegerInRaw('assignee_id', $memberIds)
            ->whereNull('done_at')
            ->whereIn('todo_list_id', TodoList::query()->where('group_id', $locked->getKey())->select('id'))
            ->update(['assignee_id' => null]);
    }
}
