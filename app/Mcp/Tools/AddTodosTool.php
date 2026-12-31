<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Group\GroupPlace;
use App\Features\GroupTodo\Actions\AddMessageToTodos;
use App\Features\GroupTodo\Actions\ImportTodos;
use App\Features\GroupTodo\Data\ImportedTodo;
use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\Serializers\McpTodoSerializer;
use App\Features\GroupTodo\TodoInput;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Attributes\WritesOnce;
use App\Mcp\WrittenOnce;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Todo;
use App\Support\Feature;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add-todos')]
#[Title('Add to what is to be done')]
#[Description('Add one to-do or many: with group_id to a list of that group, which all its members see, and only who is put in charge is notified, else to your own, which nobody else sees and an AI account does not have. Look with list-todos first, for the list meant and what is on it. Send a list in one call, in order. What takes place at a time goes in the calendar.')]
#[IsDestructive(false)]
#[Writes]
#[WritesOnce]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class AddTodosTool extends TodoTool
{
    private const MOST = 100;

    private const OF_ONE = ['title', 'note', 'due', 'assignee_id', 'starred'];

    public function __construct(private readonly ImportTodos $add, private readonly AddMessageToTodos $addMessage, private readonly WrittenOnce $once) {}

    protected function answerTo(Request $request, Member $member): Response|ResponseFactory
    {
        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        self::refuseUnknown($request->all(), ['group_id', 'list_id', 'new_list', 'todos', 'talk_message_id']);
        $where = $request->validate([
            'group_id' => ['nullable', 'integer', 'min:1'],
            'list_id' => ['nullable', 'integer', 'min:1', 'prohibits:new_list'],
            'new_list' => ['nullable', 'string', 'max:60'],
            'talk_message_id' => ['nullable', 'integer', 'min:1', 'prohibits:new_list'],
        ]);
        $todos = self::todos($request);

        return $this->once->orWhatItMade(fn (): Response|ResponseFactory => $this->put($member, $where, $todos));
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  list<ImportedTodo>  $todos
     */
    private function put(Member $member, array $where, array $todos): Response|ResponseFactory
    {
        if (! isset($where['group_id'])) {
            if (! GroupTodoAccess::canKeepOwn($member)) {
                return Response::error('Send group_id: this is an AI account, which keeps no to-dos of its own.');
            }
            if (array_filter($where) !== [] || array_any($todos, static fn (ImportedTodo $todo): bool => $todo->assigneeId !== null)) {
                return Response::error('Send group_id, the group whose list it is: list-todos without arguments names the lists of all your groups. Your own to-dos have no list, no talk message and nobody in charge.');
            }

            return self::answer(($this->add)($member, null, $todos), $todos);
        }
        $group = Group::find((int) $where['group_id']);
        if ($group === null || ! GroupTodoAccess::canUse($group, $member)) {
            return $this->refused();
        }
        if (isset($where['talk_message_id'])) {
            return count($todos) === 1
                ? $this->fromMessage($member, $group, (int) $where['talk_message_id'], $todos[0], isset($where['list_id']) ? (int) $where['list_id'] : null)
                : Response::error('A talk message makes one to-do: send one with talk_message_id, and the others without it.');
        }
        if (! isset($where['list_id'])) {
            return self::answer($this->add->intoNewList($member, $group, $where['new_list'] ?? null, $todos), $todos);
        }
        $list = $group->todoLists()->find((int) $where['list_id']);

        return $list === null ? $this->refused() : self::answer(($this->add)($member, $list->setRelation('group', $group), $todos), $todos);
    }

    /** @return list<ImportedTodo> */
    private static function todos(Request $request): array
    {
        foreach (is_array($request->get('todos')) ? $request->get('todos') : [] as $one) {
            self::refuseUnknown(is_array($one) ? $one : [], self::OF_ONE, ' of a to-do');
        }
        $rules = TodoInput::rules();
        $sent = $request->validate([
            'todos' => ['required', 'array', 'list', 'max:'.self::MOST],
            'todos.*' => ['array'],
            'todos.*.title' => $rules['title'],
            'todos.*.note' => $rules['note'],
            'todos.*.due' => $rules['due'],
            'todos.*.assignee_id' => $rules['assignee'],
            'todos.*.starred' => $rules['starred'],
        ])['todos'];

        return array_map(static fn (array $one): ImportedTodo => new ImportedTodo($one['title'], $one['note'] ?? null, $one['due'] ?? null, assigneeId: isset($one['assignee_id']) ? (int) $one['assignee_id'] : null, starred: (bool) ($one['starred'] ?? false)), $sent);
    }

    private function fromMessage(Member $member, Group $group, int $messageId, ImportedTodo $todo, ?int $listId): Response|ResponseFactory
    {
        $message = GroupPlace::openSections($group, $member)['talk'] ? GroupMessage::query()->whereBelongsTo($group)->find($messageId) : null;
        if ($message === null) {
            return $this->refused();
        }
        $made = ($this->addMessage)($member, $message->setRelation('group', $group), new TodoData($todo->title, $todo->note, $todo->due, $todo->assigneeId, $listId, $todo->starred))?->todo;

        return $made === null ? $this->refused() : self::answer([$made], [$todo], added: $made->wasRecentlyCreated);
    }

    /**
     * @param  list<Todo>  $made
     * @param  list<ImportedTodo>  $sent
     */
    private static function answer(array $made, array $sent, bool $added = true): ResponseFactory
    {
        $todos = McpTodoSerializer::todos(new Collection($made)->load(['list.group', 'assignee', 'member', 'doneBy']));

        return Response::structured([
            'added' => $added,
            'todos' => $todos,
            'note' => match (true) {
                ! $added => null,
                ($made[0] ?? null)?->list?->is_plain && array_any($sent, static fn (ImportedTodo $todo): bool => $todo->due !== null || $todo->assigneeId !== null) => self::NOT_KEPT.' Put them in the note of the to-do if they matter.',
                // An AI that takes the year wrong writes a day long past and reports it done.
                array_any($todos, static fn (array $todo): bool => $todo['late']) => 'Some of these days are over: today is '.now()->format('Y-m-d').'. Set them right with edit-todo if the coming ones were meant.',
                default => null,
            },
        ]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['To-dos in one call' => self::MOST];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return array_diff_key($this->referenceSchema($schema), Feature::GroupTalk->enabled() ? [] : ['talk_message_id' => true]);
    }

    /** @return array<string, Type> */
    public function referenceSchema(JsonSchema $schema): array
    {
        return [
            'todos' => $schema->array()->required()->items($schema->object([
                'title' => $schema->string()->required()->description('At most 200 characters.'),
                'note' => $schema->string()->description('At most 2000 characters.'),
                'due' => $schema->string()->description('The last day for it, as YYYY-MM-DD, if one was said.'),
                'assignee_id' => $schema->integer()->min(1)->description('Who does it, a member of the group, if one was named.'),
                'starred' => $schema->boolean()->description('A star puts it first, for the whole group. Only if asked for.'),
            ])),
            'group_id' => $schema->integer()->min(1)->description('Omitted, they are your own.'),
            'list_id' => $schema->integer()->min(1)->description('A list of that group, from list-todos. Omitted, its first not plain.'),
            'new_list' => $schema->string()->description('The name of a list to make, in place of list_id.'),
            'talk_message_id' => $schema->integer()->min(1)->description('The talk message that asks for it, to link the two; with one to-do. One that has a to-do already is answered with that.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'added' => $schema->boolean()->required()->description('false where the message had a to-do already: todos has that one, not what you sent.'),
            'todos' => $schema->array()->items(McpTodoSerializer::schema($schema))->required(),
            'note' => $schema->string()->nullable()->required()->description('What was not kept, or that a day is over.'),
        ];
    }
}
