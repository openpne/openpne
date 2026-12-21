<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\Support;

use App\Mcp\Tools\Concerns\AnswersWithImages;
use Laravel\Mcp\Server\Tool;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * Checks an answer against its tool's declared outputSchema with every object closed, so a key the
 * declaration does not name fails here while the published schema stays open to additions.
 */
final class OutputSchemaCheck
{
    /** @var list<string> */
    public static array $violations = [];

    /**
     * @param  array<string, mixed>  $result  the tools/call result as it goes on the wire
     */
    public static function inspect(Tool $tool, array $result): void
    {
        // Decoded without assoc, so the validator sees objects and arrays as a client does.
        $wire = json_decode((string) json_encode($result));

        if (($wire->isError ?? false) === true) {
            return;
        }

        $declared = $tool->toArray()['outputSchema'] ?? null;
        $structured = $wire->structuredContent ?? null;

        if ($declared === null || $structured === null) {
            if ($declared !== $structured) {
                self::$violations[] = $tool->name().': '.($declared === null ? 'answers structuredContent without an outputSchema' : 'declares an outputSchema but answered without structuredContent');
            }

            return;
        }

        // docs/mcp-tools.md promises the JSON as text from every tool but the picture ones.
        if (! in_array(AnswersWithImages::class, class_uses_recursive($tool), true) && json_decode($wire->content[0]->text ?? 'null') != $structured) {
            self::$violations[] = $tool->name().': answered structuredContent without the same JSON as its first text content';
        }

        $outcome = (new Validator)->validate($structured, json_decode((string) json_encode(self::closed($declared))));

        if (! $outcome->isValid()) {
            self::$violations[] = $tool->name().': '.json_encode((new ErrorFormatter)->format($outcome->error()), JSON_UNESCAPED_SLASHES);
        }
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    public static function closed(array $schema): array
    {
        if (isset($schema['properties'])) {
            $schema['additionalProperties'] = false;
            $schema['properties'] = array_map(self::closed(...), $schema['properties']);
        }

        if (isset($schema['items'])) {
            $schema['items'] = self::closed($schema['items']);
        }

        if (isset($schema['anyOf'])) {
            $schema['anyOf'] = array_map(self::closed(...), $schema['anyOf']);
        }

        return $schema;
    }
}
