<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\PostKind;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;

/** One tool for the same act on several kinds of post, which are named by `post_type` and `post_id` together. */
abstract class PostKindTool extends McpTool
{
    protected const REFUSED = 'No such post — or it is not yours to do this with.';

    /** Bytes, not characters: the TEXT column's own size, which MySQL enforces at insert time. */
    protected const BODY_MAX_BYTES = 65535;

    /** @return list<PostKind> */
    abstract protected function kinds(): array;

    public function anyOfFeatures(): array
    {
        $features = [];

        foreach ($this->kinds() as $kind) {
            $features[$kind->feature()->value] = $kind->feature();
        }

        return array_values($features);
    }

    /** What this site offers now; a kind whose unit is off is refused by name, as tools/list leaves it out. */
    protected function offers(PostKind $kind): bool
    {
        return $kind->feature()->enabled();
    }

    /** @return array{0: PostKind, 1: int} */
    protected function named(Request $request): array
    {
        $validated = $request->validate([
            'post_type' => ['required', 'string', Rule::in(self::values($this->offered()))],
            'post_id' => ['required', 'integer', 'min:1'],
        ]);

        return [PostKind::from($validated['post_type']), (int) $validated['post_id']];
    }

    /**
     * @return array<string, Type>
     */
    final public function schema(JsonSchema $schema): array
    {
        return $this->arguments($schema, $this->offered());
    }

    /**
     * @return array<string, Type>
     */
    final public function referenceSchema(JsonSchema $schema): array
    {
        return $this->arguments($schema, $this->kinds());
    }

    /**
     * @param  list<PostKind>  $kinds
     * @return array<string, Type>
     */
    protected function arguments(JsonSchema $schema, array $kinds): array
    {
        $type = $schema->string()->required()->description('What kind of post it is.');
        $sources = array_map(fn (PostKind $kind): string => $kind->value.': '.$kind->idSource(), $kinds);

        return [
            // An empty enum is no valid schema; the site then offers nothing, and the rule refuses whatever is sent.
            'post_type' => $kinds === [] ? $type : $type->enum(self::values($kinds)),
            'post_id' => $schema->integer()->min(1)->required()
                ->description('Which one, by the id the reading tools give. '.implode('; ', $sources).'.'),
        ];
    }

    /** @return list<PostKind> */
    protected function offered(): array
    {
        return array_values(array_filter($this->kinds(), $this->offers(...)));
    }

    /**
     * @param  list<PostKind>  $kinds
     * @return list<string>
     */
    protected static function values(array $kinds): array
    {
        return array_map(fn (PostKind $kind): string => $kind->value, $kinds);
    }
}
