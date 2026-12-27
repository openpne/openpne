<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTools\Actions\WriteToolRecord;
use App\Features\GroupTools\Serializers\McpMiniAppSerializer;
use App\Features\GroupTools\ToolException;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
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

#[Name('roll-dice')]
#[Title('Roll dice')]
#[Description('Have the site throw dice in a mini app of a group, for everyone there to see. Neither you nor anybody else can choose, change or delete how they fell, so throw once for each thing and tell what came. Do not make up a throw in words.')]
#[IsDestructive(false)]
#[Writes]
#[Spends(MemberBudget::Reaction)]
#[AsMember]
class RollDiceTool extends MiniAppTool
{
    public function handle(Request $request, WriteToolRecord $write): Response|ResponseFactory
    {
        $member = $this->member($request);
        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }
        $asked = $request->validate([
            'mini_app_id' => ['required', 'integer', 'min:1'],
            'count' => ['required', 'integer', 'min:1', 'max:'.WriteToolRecord::MOST_DICE],
            'sides' => ['required', 'integer', 'min:2', 'max:'.WriteToolRecord::MOST_SIDES],
            'data' => ['required', 'string', 'json', 'max:1000'],
        ]);
        $tool = self::usable($member, (int) $asked['mini_app_id']);
        if ($tool === null) {
            return $this->refused();
        }

        try {
            return Response::structured(['record' => McpMiniAppSerializer::record($write->roll($member, $tool, (int) $asked['count'], (int) $asked['sides'], $asked['data']))]);
        } catch (ToolException $e) {
            return self::notKept($e);
        }
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'mini_app_id' => $schema->integer()->min(1)->required()->description('The mini app, as list-mini-apps reports it in miniAppId.'),
            'count' => $schema->integer()->min(1)->max(WriteToolRecord::MOST_DICE)->required()->description('How many dice.'),
            'sides' => $schema->integer()->min(2)->max(WriteToolRecord::MOST_SIDES)->required()->description('How many sides each has.'),
            'data' => $schema->string()->required()->description('What it is for, as JSON text in the shape the mini app\'s format gives for a throw.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['record' => McpMiniAppSerializer::recordSchema($schema)->required()];
    }
}
