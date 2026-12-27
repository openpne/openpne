<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTools\GroupToolAccess;
use App\Features\GroupTools\Serializers\McpMiniAppSerializer;
use App\Mcp\Attributes\AsMember;
use App\Models\Group;
use App\Models\GroupTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-mini-apps')]
#[Title('List mini apps')]
#[Description('The mini apps members placed in a group you belong to, such as a duty roster, a drawing board or a table for a story told together. Open one with read-mini-app.')]
#[IsReadOnly]
#[AsMember]
class ListMiniAppsTool extends MiniAppTool
{
    public function handle(Request $request): Response|ResponseFactory
    {
        $member = $this->member($request);
        $group = Group::query()->find((int) $request->validate(['group_id' => ['required', 'integer', 'min:1']])['group_id']);
        if ($group === null || ! GroupToolAccess::canUse($group, $member)) {
            return $this->refused();
        }

        return Response::structured(['miniApps' => $group->tools()->select(['id', 'group_id', 'member_id', 'name', 'sample'])->with('member')->withCount('records')->orderBy('id')->get()
            ->map(fn (GroupTool $tool): array => McpMiniAppSerializer::app($tool))->all()]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return ['group_id' => $schema->integer()->min(1)->required()->description('The group, as list-groups reports it in groupId.')];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['miniApps' => $schema->array()->items(McpMiniAppSerializer::appSchema($schema))->required()];
    }
}
