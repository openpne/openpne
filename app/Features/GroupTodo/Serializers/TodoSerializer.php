<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Serializers;

use App\Features\Member\Serializers\MemberRefSerializer;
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
            'title' => $todo->title,
            'note' => $todo->note,
            'due' => $todo->due_date?->format('Y-m-d'),
            'starred' => $todo->is_starred,
            'assignee' => self::ref($todo->assignee),
            'done' => $todo->done_at !== null,
            'doneBy' => self::ref($todo->doneBy),
            'author' => self::ref($todo->member),
            // The way back to what was said about it.
            'messageId' => Feature::GroupTalk->enabled() ? $todo->group_message_id : null,
        ];
    }

    /**
     * @param  Collection<int, TodoList>  $lists  as ReadTodos::lists() reads them
     * @return list<array{id: int, name: string, plain: bool, doneCount: int, todos: list<array<string, mixed>>}>
     */
    public static function lists(Collection $lists): array
    {
        return $lists->toBase()->map(static fn (TodoList $list): array => [
            'id' => $list->getKey(),
            'name' => $list->name,
            'plain' => $list->is_plain,
            'doneCount' => (int) $list->getAttribute('done_count'),
            'todos' => self::todos($list->todos->concat($list->latestDone)),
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
