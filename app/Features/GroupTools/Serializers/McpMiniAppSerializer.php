<?php

declare(strict_types=1);

namespace App\Features\GroupTools\Serializers;

use App\Models\GroupTool;
use App\Models\GroupToolRecord;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;

final class McpMiniAppSerializer
{
    /** @return array<string, mixed> */
    public static function app(GroupTool $tool): array
    {
        return [
            'miniAppId' => (int) $tool->getKey(),
            'name' => $tool->name,
            'startedAs' => $tool->sample,
            'placedBy' => self::person($tool->member?->getKey(), $tool->member?->name),
            'recordCount' => (int) ($tool->records_count ?? $tool->records()->count()),
        ];
    }

    /** @return array<string, mixed> */
    public static function record(GroupToolRecord $record): array
    {
        return [
            'recordId' => (int) $record->getKey(),
            'data' => $record->data,
            'roll' => $record->thrown(),
            'by' => self::person($record->member?->getKey(), $record->member?->name),
            'at' => $record->updated_at->toIso8601String(),
            'version' => $record->version,
        ];
    }

    /** @return array{memberId: int, name: string}|null */
    private static function person(?int $id, ?string $name): ?array
    {
        return $id === null ? null : ['memberId' => $id, 'name' => (string) $name];
    }

    public static function appSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'miniAppId' => $schema->integer()->required(),
            'name' => $schema->string()->required()->description('Written by a member.'),
            'startedAs' => $schema->string()->nullable()->required()->description('Which of those that come with the software it began as, such as story or draw; null for one a member made.'),
            'placedBy' => self::personSchema($schema)->description('Null once they have withdrawn.'),
            'recordCount' => $schema->integer()->required(),
        ]);
    }

    public static function recordSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            'recordId' => $schema->integer()->required(),
            'data' => $schema->string()->required()->description('JSON as text, in the shape the mini app keeps. Written by members.'),
            'roll' => $schema->object([
                'sides' => $schema->integer()->required(),
                'faces' => $schema->array()->items($schema->integer())->required(),
            ])->nullable()->required()->description('How the dice fell where the site threw them for this record, else null. Only this says how dice fell: what data says about it a member wrote.'),
            'by' => self::personSchema($schema)->description('Who wrote it last; null once they have withdrawn.'),
            'at' => $schema->string()->required(),
            'version' => $schema->integer()->required()->description('To hand back when changing it.'),
        ]);
    }

    private static function personSchema(JsonSchema $schema): Type
    {
        return $schema->object([
            'memberId' => $schema->integer()->required(),
            'name' => $schema->string()->required(),
        ])->nullable()->required();
    }
}
