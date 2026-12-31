<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTodo\Actions\MarkTodoDone;
use App\Features\GroupTodo\Actions\UpdateTodo;
use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\Serializers\McpTodoSerializer;
use App\Features\GroupTodo\TodoInput;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Models\Member;
use App\Models\Todo;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('edit-todo')]
#[Title('Change a to-do, or mark it as done')]
#[Description('Mark a to-do as done, say who does it, or change it: any of a group you are in, or one of your own. Send only what changes. Only who is put in charge is notified. Take from somebody what they are in charge of only when a member asks for it.')]
#[IsIdempotent]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class EditTodoTool extends TodoTool
{
    /** The tool's argument => the form's field. */
    private const FIELDS = ['title' => 'title', 'note' => 'note', 'due' => 'due', 'assignee_id' => 'assignee', 'list_id' => 'list', 'starred' => 'starred'];

    public function __construct(private readonly UpdateTodo $update, private readonly MarkTodoDone $mark) {}

    protected function answerTo(Request $request, Member $member): Response|ResponseFactory
    {
        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        self::refuseUnknown($request->all(), ['todo_id', 'done', ...array_keys(self::FIELDS)]);
        $todo = self::usable($member, $request);
        if ($todo === null) {
            return $this->refused();
        }
        $sent = [];
        foreach (array_keys($request->only(array_keys(self::FIELDS))) as $argument) {
            // As of done, none sent is no change.
            if ($argument !== 'starred' || $request->get($argument) !== null) {
                $sent[self::FIELDS[$argument]] = $request->get($argument);
            }
        }
        $rules = TodoInput::rules();
        $valid = Validator::make($sent, [
            ...$rules,
            'title' => ['sometimes', ...$rules['title']],
            'list' => ['nullable', 'integer', 'min:1'],
        ])->validate();
        $done = $request->validate(['done' => ['nullable', 'boolean']])['done'] ?? null;
        if ($valid === [] && $done === null) {
            return Response::error('Nothing to change was sent.');
        }
        if ($todo->list === null && array_intersect_key($valid, ['assignee' => true, 'list' => true]) !== []) {
            return Response::error('One of your own is on no list and in nobody else\'s charge. To give it to a group, add it there with add-todos.');
        }

        $now = DB::transaction(function () use ($member, $todo, $valid, $done): ?Todo {
            $now = $valid === [] ? $todo : ($this->update)($member, $todo, static fn (Todo $now): TodoData => TodoInput::over($now, $valid));

            return $now === null || $done === null ? $now : ($this->mark)($member, $now, (bool) $done);
        }, attempts: 3);

        return $now === null ? $this->refused() : self::answer($now->load(['list.group', 'assignee', 'member', 'doneBy']), $valid);
    }

    /** @param  array<string, mixed>  $sent */
    private static function answer(Todo $now, array $sent): ResponseFactory
    {
        $told = McpTodoSerializer::todo($now);

        return Response::structured(['todo' => $told, 'note' => match (true) {
            $now->list?->is_plain && array_filter(array_intersect_key($sent, ['due' => true, 'assignee' => true])) !== [] => self::NOT_KEPT,
            isset($sent['due']) && $told['late'] => 'That day is over: today is '.now()->format('Y-m-d').'.',
            default => null,
        }]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'todo_id' => $schema->integer()->min(1)->required()->description('As list-todos reports it in todoId.'),
            'done' => $schema->boolean()->description('false: it is still to be done after all.'),
            'title' => $schema->string()->description('At most 200 characters.'),
            'note' => $schema->string()->nullable()->description('In place of the note there is. Null takes it away.'),
            'due' => $schema->string()->nullable()->description('The last day for it, as YYYY-MM-DD. Null takes it away.'),
            'assignee_id' => $schema->integer()->min(1)->nullable()->description('Who does it, a member of the group. Null leaves it open.'),
            'list_id' => $schema->integer()->min(1)->description('Another list of the same group to move it to.'),
            'starred' => $schema->boolean()->description('A star puts it first, for the whole group. Only if asked for.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['todo' => McpTodoSerializer::schema($schema)->required(), 'note' => $schema->string()->nullable()->required()->description('What was not kept, or that the day is over.')];
    }
}
