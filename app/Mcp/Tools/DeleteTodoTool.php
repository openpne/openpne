<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTodo\Actions\DeleteTodo;
use App\Features\GroupTodo\Serializers\McpTodoSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Models\Member;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete-todo')]
#[Title('Delete a to-do')]
#[Description('Delete a to-do of a group for everyone, or one of your own, only when a member has asked for it: it cannot be undone. What has been done is marked with edit-todo.')]
#[IsDestructive]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class DeleteTodoTool extends TodoTool
{
    public function __construct(private readonly DeleteTodo $delete) {}

    protected function answerTo(Request $request, Member $member): Response|ResponseFactory
    {
        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $todo = self::usable($member, $request);
        if ($todo === null) {
            return $this->refused();
        }
        $was = McpTodoSerializer::todo($todo);
        ($this->delete)($member, $todo);

        return Response::structured(['deleted' => $was]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ['todo_id' => $schema->integer()->min(1)->required()->description('As list-todos reports it in todoId.')];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['deleted' => McpTodoSerializer::schema($schema)->required()->description('What it was.')];
    }
}
