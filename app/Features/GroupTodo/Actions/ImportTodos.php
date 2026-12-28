<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\Data\ImportedTodo;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Puts what a member brought from another app on one list, all of it or nothing. */
class ImportTodos
{
    public function __construct(private readonly SaveTodoList $save) {}

    /**
     * @param  list<ImportedTodo>  $todos
     * @return int how many
     *
     * @throws ValidationException
     */
    public function intoNewList(Member $author, Group $group, string $name, array $todos): int
    {
        return DB::transaction(function () use ($author, $group, $name, $todos): int {
            self::holdAlone($author, $group);

            return $this($author, ($this->save)($author, $group, null, $name, false)->setRelation('group', $group), $todos);
        }, attempts: 3);
    }

    /**
     * @param  TodoList|null  $list  null for the member's own
     * @param  list<ImportedTodo>  $todos
     * @return int how many
     *
     * @throws ValidationException
     */
    public function __invoke(Member $author, ?TodoList $list, array $todos): int
    {
        if (! ($list === null ? GroupTodoAccess::canKeepOwn($author) : GroupTodoAccess::canUse($list->group, $author))) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($author, $list, $todos): int {
            self::holdAlone($author, $list?->group);
            TodoRules::holdList($list);
            TodoRules::assertRoom($author, $list, count(array_filter($todos, static fn (ImportedTodo $todo): bool => ! $todo->done)));
            $now = now();
            foreach ($todos as $todo) {
                Todo::query()->create([
                    'todo_list_id' => $list?->getKey(),
                    'owner_id' => $list === null ? $author->getKey() : null,
                    'member_id' => $author->getKey(),
                    'title' => $todo->title,
                    'note' => $todo->note,
                    'due_date' => $list?->is_plain ? null : $todo->due,
                    // Who did it is not known here: the names of another app are nobody's on this site.
                    'done_at' => $todo->done ? $now : null,
                ]);
            }

            return count($todos);
        }, attempts: 3);
    }

    /** Two at once would each find room for hundreds. Taken first, as a list made here holds the group's row too. */
    private static function holdAlone(Member $author, ?Group $group): void
    {
        ($group ?? $author)->newQuery()->whereKey(($group ?? $author)->getKey())->lockForUpdate()->first(['id']);
    }
}
