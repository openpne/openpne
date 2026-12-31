<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\Data\ImportedTodo;
use App\Features\GroupTodo\Events\PutInCharge;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Puts several on one list at once, as what a member brought from another app: all of them or nothing. */
class ImportTodos
{
    public function __construct(private readonly SaveTodoList $save) {}

    /**
     * @param  list<ImportedTodo>  $todos
     * @param  string|null  $name  null for the list used where none is named (SaveTodoList::usual())
     * @return list<Todo>
     *
     * @throws ValidationException
     */
    public function intoNewList(Member $author, Group $group, ?string $name, array $todos): array
    {
        return DB::transaction(function () use ($author, $group, $name, $todos): array {
            self::holdAlone($author, $group);

            $list = $name === null ? $this->save->usual($author, $group) : ($this->save)($author, $group, null, $name, false);

            return $this($author, $list->setRelation('group', $group), $todos);
        }, attempts: 3);
    }

    /**
     * @param  TodoList|null  $list  null for the member's own
     * @param  list<ImportedTodo>  $todos
     * @return list<Todo>
     *
     * @throws ValidationException
     */
    public function __invoke(Member $author, ?TodoList $list, array $todos): array
    {
        if (! ($list === null ? GroupTodoAccess::canKeepOwn($author) : GroupTodoAccess::canUse($list->group, $author))) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($author, $list, $todos): array {
            self::holdAlone($author, $list?->group);
            TodoRules::holdList($list, $author);
            TodoRules::assertRoom($author, $list, count(array_filter($todos, static fn (ImportedTodo $todo): bool => ! $todo->done)));
            $people = array_unique(array_filter(array_map(static fn (ImportedTodo $todo): ?int => $todo->assigneeId, $todos)));
            foreach ($list === null || $list->is_plain ? [] : $people as $person) {
                TodoRules::assertInGroup($person, (int) $list->group_id);
            }
            $now = now();
            $made = [];
            // The newest stands first on a list, so the last of them is made first.
            foreach (array_reverse($todos) as $todo) {
                $made[] = Todo::query()->create([
                    'todo_list_id' => $list?->getKey(),
                    'owner_id' => $list === null ? $author->getKey() : null,
                    'member_id' => $author->getKey(),
                    'title' => $todo->title,
                    'note' => $todo->note,
                    'due_date' => $list?->is_plain ? null : $todo->due,
                    'assignee_id' => $list === null || $list->is_plain ? null : $todo->assigneeId,
                    'is_starred' => $todo->starred,
                    // Who did it is not known here: the names of another app are nobody's on this site.
                    'done_at' => $todo->done ? $now : null,
                ]);
            }

            $made = array_reverse($made);
            if ($list !== null) {
                PutInCharge::tell($author, (int) $list->group_id, $made);
            }

            return $made;
        }, attempts: 3);
    }

    /** Two at once would each find room for hundreds. Taken first, as a list made here holds the group's row too. */
    private static function holdAlone(Member $author, ?Group $group): void
    {
        ($group ?? $author)->newQuery()->whereKey(($group ?? $author)->getKey())->lockForUpdate()->first(['id']);
    }
}
