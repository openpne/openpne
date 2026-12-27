<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Polls\Queries\PollVoters;
use App\Features\Polls\Serializers\McpPollSerializer;
use App\Support\Feature;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

abstract class PollTool extends McpTool
{
    protected const REFUSED = 'No such poll — or it is not yours to read.';

    public function features(): array
    {
        return [Feature::Polls];
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Names per choice, the count being exact' => PollVoters::PER_OPTION];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['poll' => McpPollSerializer::detailSchema($schema)->required()];
    }
}
