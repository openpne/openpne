<?php

declare(strict_types=1);

namespace App\Features\Reactions\Serializers;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/** What the MCP tools say of the reactions to a post, from what ReactionAggregates answers. */
final class McpReactionSerializer
{
    /**
     * A word's or a picture's name in place of its face, whose image a bearer client cannot fetch.
     *
     * @param  list<array{emoji: string, count: int, mine: bool, face?: array{name: string, color: string|null, textColor: string|null, imageUrl: string|null}}>  $chips
     * @return list<array{emoji: string, count: int, mine: bool, name?: string}>
     */
    public static function chips(array $chips): array
    {
        return array_map(static fn (array $chip): array => [
            'emoji' => $chip['emoji'],
            'count' => $chip['count'],
            'mine' => $chip['mine'],
        ] + (isset($chip['face']) ? ['name' => $chip['face']['name']] : []), $chips);
    }

    public static function schema(JsonSchema $schema): Type
    {
        return $schema->array()->items($schema->object([
            'emoji' => $schema->string()->required(),
            'count' => $schema->integer()->required(),
            'mine' => $schema->boolean()->required(),
            'name' => $schema->string()->description('What it says or shows, for a reaction of this site\'s own.'),
        ]));
    }
}
