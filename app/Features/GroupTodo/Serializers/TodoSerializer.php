<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Serializers;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\Feature;
use Illuminate\Support\Collection;

/** A day is Y-m-d as written: an instant would move by the reader's own time zone. */
final class TodoSerializer
{
    /**
     * @param  Collection<int, Todo>  $todos
     * @return list<array<string, mixed>>
     */
    public static function todos(Collection $todos): array
    {
        return $todos->toBase()->map(self::todo(...))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function todo(Todo $todo): array
    {
        $group = $todo->relationLoaded('list') && $todo->list?->relationLoaded('group') === true ? $todo->list->group : null;

        return [
            'id' => $todo->getKey(),
            'listId' => $todo->todo_list_id,
            // Only where the page is not of one group.
            'group' => $group === null ? null : ['id' => $group->getKey(), 'name' => $group->name],
            'listName' => $group === null ? null : $todo->list->name,
            'title' => $todo->title,
            'note' => $todo->note,
            'due' => $todo->due_date?->format('Y-m-d'),
            'starred' => $todo->is_starred,
            'position' => $todo->position,
            'assignee' => self::ref($todo->assignee),
            'done' => $todo->done_at !== null,
            'doneBy' => self::ref($todo->doneBy),
            'author' => self::ref($todo->member),
            // The way back to what was said about it.
            'messageId' => Feature::GroupTalk->enabled() ? $todo->group_message_id : null,
        ];
    }

    /** @return array{id: int, name: string, plain: bool, doneCount: int, group: array{id: int, name: string}, todos: list<array<string, mixed>>} */
    public static function list(TodoList $list, Group $group): array
    {
        return [
            'id' => $list->getKey(),
            'name' => $list->name,
            'plain' => $list->is_plain,
            'doneCount' => (int) $list->getAttribute('done_count'),
            'group' => ['id' => $group->getKey(), 'name' => $group->name],
            'todos' => self::todos($list->todos->concat($list->latestDone)),
        ];
    }

    /**
     * @param  Collection<int, TodoList>  $lists  as ReadTodos::choice() reads them
     * @return list<array{id: int, name: string, plain: bool, left: int, group: array{id: int, name: string}}>
     */
    public static function choice(Collection $lists): array
    {
        return $lists->toBase()->map(static fn (TodoList $list): array => [
            'id' => $list->getKey(),
            'name' => $list->name,
            'plain' => $list->is_plain,
            'left' => (int) $list->getAttribute('open_count'),
            'group' => ['id' => $list->group->getKey(), 'name' => $list->group->name],
        ])->values()->all();
    }

    /**
     * @param  array{todos: Collection<int, Todo>, plain: Collection<int, TodoList>}  $ahead
     * @return array{todos: list<array<string, mixed>>, plain: list<array{id: int, name: string, left: int}>}
     */
    public static function ahead(array $ahead): array
    {
        return [
            'todos' => self::todos($ahead['todos']),
            'plain' => $ahead['plain']->toBase()->map(static fn (TodoList $list): array => ['id' => $list->getKey(), 'name' => $list->name, 'left' => (int) $list->getAttribute('open_count')])->values()->all(),
        ];
    }

    /** @return array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool}|null */
    private static function ref(?Member $member): ?array
    {
        return $member === null ? null : MemberRefSerializer::ref($member);
    }
}
