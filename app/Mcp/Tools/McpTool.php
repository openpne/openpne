<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Attributes\Writes;
use App\Mcp\McpAbilities;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Auth\AuthenticationException;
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
     * Every unit the tool needs; each feature's base lists its own and nothing adds a condition
     * elsewhere, so this list is the whole of when the tool is offered.
     *
     * @return list<Feature>
     */
    public function features(): array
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

    /** A tool that writes calls this before it reads any argument, so a read-only token learns nothing from the answer. */
    protected function refuseMissingWrite(Member $member): ?Response
    {
        return $this->writes() && ! $member->tokenCan(McpAbilities::WRITE) ? Response::error(self::MISSING_WRITE) : null;
    }

    /** The endpoint authenticated before any tool ran (routes/ai.php). */
    protected function member(Request $request): Member
    {
        $member = $request->user();

        return $member instanceof Member ? $member : throw new AuthenticationException;
    }

    protected function refused(): Response
    {
        return Response::error(static::REFUSED);
    }
}
