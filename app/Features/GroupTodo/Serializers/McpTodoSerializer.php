<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Serializers;

use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Collection;

/** A day is Y-m-d as written, on the site's clock, never an instant. */
final class McpTodoSerializer
{
    /** Of a note, where hundreds are listed. */
    private const NOTE = 200;

    /**
     * @param  Collection<int, Todo>  $todos
     * @return list<array<string, mixed>>
     */
    public static function todos(Collection $todos): array
    {
        return $todos->toBase()->map(static fn (Todo $todo): array => self::todo($todo, shortNote: true))->values()->all();
    }

    /** @return array<string, mixed> */
    public static function todo(Todo $todo, bool $shortNote = false): array
    {
        $list = $todo->list;

        return [
            'todoId' => (int) $todo->getKey(),
            'groupId' => $list === null ? null : (int) $list->group_id,
            'groupName' => $list?->group->name,
            'listId' => $list === null ? null : (int) $list->getKey(),
            'listName' => $list?->name,
            'title' => $todo->title,
            'note' => $todo->note === null || ! $shortNote ? $todo->note : mb_substr($todo->note, 0, self::NOTE).(mb_strlen($todo->note) > self::NOTE ? '…' : ''),
            // A plain list shows neither.
            'due' => $list?->is_plain ? null : $todo->due_date?->format('Y-m-d'),
            'late' => ! $list?->is_plain && $todo->done_at === null && $todo->due_date !== null && $todo->due_date->lessThan(now()->startOfDay()),
            'starred' => $todo->is_starred,
            ...self::person('assignee', $list?->is_plain ? null : $todo->assignee),
            'done' => $todo->done_at !== null,
            ...self::person('doneBy', $todo->doneBy),
            ...self::person('author', $todo->member),
            'talkMessageId' => $todo->group_message_id === null || ! Feature::GroupTalk->enabled() ? null : (int) $todo->group_message_id,
        ];
    }

    /**
     * @param  Collection<int, TodoList>  $lists
     * @return list<array{listId: int, name: string, plain: bool}>
     */
    public static function lists(Collection $lists): array
    {
        return $lists->toBase()->map(static fn (TodoList $list): array => ['listId' => (int) $list->getKey(), 'name' => $list->name, 'plain' => $list->is_plain, 'groupId' => (int) $list->group_id, 'groupName' => $list->group->name])->values()->all();
    }

    /** @return array<string, int|string|bool|null> */
    private static function person(string $as, ?Member $member): array
    {
        return ["{$as}Id" => $member?->getKey(), "{$as}Name" => $member?->name, "{$as}IsAi" => $member?->isAiAccount()];
    }

    public static function schema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'todoId' => $schema->integer()->required(),
            'groupId' => $schema->integer()->nullable()->required()->description('Null for one of your own, which nobody else sees.'),
            'groupName' => $schema->string()->nullable()->required(),
            'listId' => $schema->integer()->nullable()->required(),
            'listName' => $schema->string()->nullable()->required(),
            'title' => $schema->string()->required(),
            'note' => $schema->string()->nullable()->required()->description('In a list of them its first '.self::NOTE.' characters.'),
            'due' => $schema->string()->nullable()->required()->description('The last day for it, as YYYY-MM-DD.'),
            'late' => $schema->boolean()->required()->description('Whether that day is over and it is not done.'),
            'starred' => $schema->boolean()->required()->description('To be done before the others, whatever their days.'),
            ...self::personSchema($schema, 'assignee', 'Who does it; null while nobody has it.'),
            'done' => $schema->boolean()->required(),
            ...self::personSchema($schema, 'doneBy', 'Who marked it as done.'),
            ...self::personSchema($schema, 'author', 'Who added it.'),
            'talkMessageId' => $schema->integer()->nullable()->required()->description('The talk message it was made from.'),
        ]);
    }

    /** @return array<string, Type> */
    private static function personSchema(JsonSchema $schema, string $as, string $says): array
    {
        return ["{$as}Id" => $schema->integer()->nullable()->required()->description($says), "{$as}Name" => $schema->string()->nullable()->required(), "{$as}IsAi" => $schema->boolean()->nullable()->required()];
    }

    /** @return array<string, Type> */
    public static function listsSchema(JsonSchema $schema): array
    {
        return ['lists' => $schema->array()->required()->description('The lists of the group asked for, or of all your groups, the empty ones too.')->items($schema->object([
            'listId' => $schema->integer()->required(),
            'name' => $schema->string()->required(),
            'plain' => $schema->boolean()->required()->description('Lines to tick, as of shopping: its to-dos have neither a day nor somebody in charge.'),
            'groupId' => $schema->integer()->required(),
            'groupName' => $schema->string()->required(),
        ]))];
    }
}
