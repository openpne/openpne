<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\Queries\ReadTodos;
use App\Features\GroupTodo\Serializers\McpTodoSerializer;
use App\Features\GroupTodo\TodoRules;
use App\Mcp\Attributes\AsMember;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-todos')]
#[Title('Read what is to be done')]
#[Description('What is still to be done. Without group_id: what you are in charge of in all your groups, what nobody has taken on yet, your own, whose groupId is null (nobody else sees those: where others read never tell of them unless the person you work for asks you to), and the lists of all your groups. With group_id: every to-do of that group, whoever is in charge. Starred first, in each part. Lists are renamed and deleted by a member on the group\'s page, not here.')]
#[IsReadOnly]
#[AsMember]
class ListTodosTool extends TodoTool
{
    public function __construct(private readonly ReadTodos $read) {}

    protected function answerTo(Request $request, Member $member): Response|ResponseFactory
    {
        $asked = $request->validate(['group_id' => ['nullable', 'integer', 'min:1'], 'todo_id' => ['nullable', 'integer', 'min:1'], 'done' => ['nullable', 'boolean']]);
        $done = (bool) ($asked['done'] ?? false);

        if (isset($asked['todo_id'])) {
            $todo = self::usable($member, $request);

            return $todo === null ? $this->refused() : self::answer(new Collection, [McpTodoSerializer::todo($todo)], null);
        }
        if (isset($asked['group_id'])) {
            $group = Group::find((int) $asked['group_id']);
            if ($group === null || ! GroupTodoAccess::canUse($group, $member)) {
                return $this->refused();
            }
            $lists = $this->read->lists((int) $group->getKey());
            $todos = $lists->each(static fn (TodoList $list) => $list->setRelation('group', $group))
                ->flatMap(static fn (TodoList $list) => ($done ? $list->latestDone : $list->todos)->each(static fn (Todo $todo) => $todo->setRelation('list', $list)));

            return self::answer($lists, McpTodoSerializer::todos($todos), $lists->isEmpty() ? 'This group has no list yet: add-todos makes one.' : null);
        }

        $mine = $this->read->mine($member);
        $standing = static fn (Collection $todos): Collection => $todos->filter(static fn (Todo $todo): bool => ($todo->done_at !== null) === $done);
        $todos = $done
            ? $standing($mine['assigned'])->concat($standing($mine['free']))->concat($mine['ownDone'])
            : $standing($mine['assigned'])->concat($mine['own'])->concat($standing($mine['free']));
        $lists = $this->read->listsOf($member);

        return self::answer($lists, McpTodoSerializer::todos($todos), implode(' ', array_filter([
            match (true) {
                $done => 'Of the groups, only what was done in the last 12 hours is here, and nothing that others were in charge of. Ask with group_id for more.',
                $todos->isEmpty() => 'Nothing is left for you to do. What others are in charge of is read with group_id, from list-groups.',
                $standing($mine['free'])->count() >= ReadTodos::FREE => 'Of what nobody has taken on, only the '.ReadTodos::FREE.' most urgent are here. Ask with group_id for the rest.',
                default => null,
            },
            $lists->count() >= ReadTodos::LISTS ? 'Only the '.ReadTodos::LISTS.' newest lists are here. Ask with group_id for the others.' : null,
        ])) ?: null);
    }

    /**
     * @param  Collection<int, TodoList>  $lists
     * @param  list<array<string, mixed>>  $todos
     */
    private static function answer(Collection $lists, array $todos, ?string $note): ResponseFactory
    {
        return Response::structured(['today' => now()->format('Y-m-d'), 'lists' => McpTodoSerializer::lists($lists), 'todos' => $todos, 'note' => $note]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['To-dos still to be done in one group' => TodoRules::MOST_OPEN, 'Done to-dos answered, of each list' => ReadTodos::DONE, 'To-dos nobody has taken on, without group_id' => ReadTodos::FREE, 'Lists, without group_id' => ReadTodos::LISTS];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->description('Only this group\'s.'),
            'todo_id' => $schema->integer()->min(1)->description('Only this one, with its whole note.'),
            'done' => $schema->boolean()->description('true for the latest that are done, instead.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'today' => $schema->string()->required()->description('The day it is on the site\'s clock.'),
            ...McpTodoSerializer::listsSchema($schema),
            'todos' => $schema->array()->items(McpTodoSerializer::schema($schema))->required(),
            'note' => $schema->string()->nullable()->required()->description('What this answer leaves out, or what to do next.'),
        ];
    }
}
