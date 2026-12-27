<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTools\Actions\WriteToolRecord;
use App\Features\GroupTools\Serializers\McpMiniAppSerializer;
use App\Features\GroupTools\ToolException;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Models\GroupToolRecord;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('write-mini-app')]
#[Title('Write in a mini app')]
#[Description('Add, change and delete records of a mini app, all of a call or none. The records belong to everyone in the group: change what a member asked you to, or what your part in it, such as running the story, asks of you. Read the mini app first: a record has to look as its format says, and a changed one replaces the whole, so send back what stays too. Nobody is notified.')]
#[IsDestructive]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class WriteMiniAppTool extends MiniAppTool
{
    private const MOST = 20;

    public function handle(Request $request, WriteToolRecord $write): Response|ResponseFactory
    {
        $member = $this->member($request);
        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }
        $data = ['string', 'json', 'max:'.WriteToolRecord::MOST_BYTES_OF_ONE];
        $asked = $request->validate([
            'mini_app_id' => ['required', 'integer', 'min:1'],
            'add' => ['sometimes', 'nullable', 'array', 'max:'.self::MOST],
            'add.*' => ['required', ...$data],
            'change' => ['sometimes', 'nullable', 'array', 'max:'.self::MOST],
            'change.*.record_id' => ['required', 'integer', 'min:1'],
            'change.*.version' => ['required', 'integer', 'min:1'],
            'change.*.data' => ['required', ...$data],
            'delete' => ['sometimes', 'nullable', 'array', 'max:'.self::MOST],
            'delete.*' => ['required', 'integer', 'min:1'],
        ]);
        $tool = self::usable($member, (int) $asked['mini_app_id']);
        if ($tool === null) {
            return $this->refused();
        }

        try {
            $written = DB::transaction(function () use ($write, $member, $tool, $asked): array {
                $changed = array_map(fn (array $one): GroupToolRecord => $write->change($member, $tool, (int) $one['record_id'], $one['data'], (int) $one['version']), $asked['change'] ?? []);
                foreach ($asked['delete'] ?? [] as $id) {
                    $write->remove($tool, (int) $id);
                }

                return [...$changed, ...array_map(fn (string $one): GroupToolRecord => $write->add($member, $tool, $one), $asked['add'] ?? [])];
            });
        } catch (ToolException $e) {
            return self::notKept($e);
        }

        return Response::structured(['records' => array_map(McpMiniAppSerializer::record(...), array_values($written))]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'mini_app_id' => $schema->integer()->min(1)->required()->description('The mini app, as list-mini-apps reports it in miniAppId.'),
            'add' => $schema->array()->items($schema->string())->max(self::MOST)->description('New records, each its data as JSON text.'),
            'change' => $schema->array()->max(self::MOST)->items($schema->object([
                'record_id' => $schema->integer()->min(1)->required(),
                'version' => $schema->integer()->min(1)->required()->description('The version you read.'),
                'data' => $schema->string()->required()->description('The whole new data as JSON text.'),
            ]))->description('Records to change.'),
            'delete' => $schema->array()->items($schema->integer()->min(1))->max(self::MOST)->description('The recordId of each to delete.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['records' => $schema->array()->items(McpMiniAppSerializer::recordSchema($schema))->required()->description('Those changed, then those added, as they are now.')];
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Records of each kind per call' => self::MOST, 'Bytes of one record' => WriteToolRecord::MOST_BYTES_OF_ONE];
    }
}
