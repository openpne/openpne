<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Middleware\ScrubMalformedInput;
use App\Mcp\Attributes\Writes;
use App\Mcp\McpAbilities;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use ReflectionClass;

/**
 * Each feature's base narrows REFUSED to its own nouns; nothing narrows it per tool, or the set of
 * them would say what one of them alone does not.
 */
abstract class McpTool extends Tool
{
    protected const REFUSED = 'No such record — or it is not yours to read.';

    /** Missing ability is NOT hidden: the caller can act on it, and it says nothing about what exists. */
    protected const MISSING_WRITE = 'This token may only read. Writing needs the '.McpAbilities::WRITE.' ability.';

    /**
     * Every unit the tool needs, and the only condition shouldRegister() reads.
     *
     * @return list<Feature>
     */
    public function features(): array
    {
        return [];
    }

    /**
     * The arguments as every site takes them; schema() may narrow them to what this site offers.
     *
     * @return array<string, Type>
     */
    public function referenceSchema(JsonSchema $schema): array
    {
        return $this->schema($schema);
    }

    /**
     * Fixed figures a call is held to, printed in docs/mcp-tools.md; each is the constant the call itself reads.
     *
     * @return array<string, int>
     */
    public function limits(): array
    {
        return [];
    }

    final public function shouldRegister(): bool
    {
        foreach ($this->features() as $feature) {
            if (! $feature->enabled()) {
                return false;
            }
        }

        return true;
    }

    final public function writes(): bool
    {
        return (new ReflectionClass($this))->getAttributes(Writes::class) !== [];
    }

    /**
     * A tool marked #[Writes] calls this before it reads any argument, so a read-only token learns
     * nothing from the answer; it asks for the ability whether or not the mark is there, so a missing
     * mark cannot open the write.
     */
    protected function refuseMissingWrite(Member $member): ?Response
    {
        return $member->tokenCan(McpAbilities::WRITE) ? null : Response::error(self::MISSING_WRITE);
    }

    /** The endpoint authenticated before any tool ran (routes/ai.php). */
    protected function member(Request $request): Member
    {
        $member = $request->user();

        return $member instanceof Member ? $member : throw new AuthenticationException;
    }

    /**
     * What a member wrote, as the web's middleware (TrimStrings, then ScrubMalformedInput) would leave it: a tool's
     * arguments come from the raw body, which meets neither. A non-string is left for the `string` rule to refuse.
     */
    protected static function text(Request $request, string $key): mixed
    {
        $value = $request->get($key);

        return is_string($value) ? ScrubMalformedInput::scrub(Str::trim($value)) : $value;
    }

    protected function refused(): Response
    {
        return Response::error(static::REFUSED);
    }
}
