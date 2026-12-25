<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Middleware\ScrubMalformedInput;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\OnlyAsThePerson;
use App\Mcp\Attributes\Writes;
use App\Mcp\McpAbilities;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
     * Every unit the tool needs.
     *
     * @return list<Feature>
     */
    public function features(): array
    {
        return [];
    }

    /**
     * For a tool that serves several kinds of post: it is offered while any one of these is on.
     *
     * @return list<Feature>
     */
    public function anyOfFeatures(): array
    {
        return [];
    }

    /** False where the settings leave the tool with nothing to serve. */
    protected function hasSomethingToOffer(): bool
    {
        return true;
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

    /**
     * Asked on tools/list and tools/call alike, so a tool left out here cannot be called either. An
     * #[AsMember] tool is left out where the token does not carry it; an older tool that writes stays
     * listed for a read-only token and refuses in words (refuseMissingWrite()).
     */
    final public function shouldRegister(): bool
    {
        $any = $this->anyOfFeatures();

        return array_all($this->features(), fn (Feature $feature): bool => $feature->enabled())
            && ($any === [] || array_any($any, fn (Feature $feature): bool => $feature->enabled()))
            && $this->hasSomethingToOffer()
            && (! $this->asMember() || self::tokenCarries([McpAbilities::MEMBER, ...($this->writes() ? [McpAbilities::WRITE] : [])]))
            && (! $this->readsMessages() || self::tokenReachesMessages())
            && (! $this->onlyAsThePerson() || self::speaksForAPerson());
    }

    final public function asMember(): bool
    {
        return (new ReflectionClass($this))->getAttributes(AsMember::class) !== [];
    }

    /** Whether the tool serves the direct messages, which a grant may leave out. */
    public function readsMessages(): bool
    {
        return false;
    }

    protected static function tokenReachesMessages(): bool
    {
        $member = Auth::user();

        return $member instanceof Member && McpAbilities::reachesMessages($member);
    }

    final public function onlyAsThePerson(): bool
    {
        return (new ReflectionClass($this))->getAttributes(OnlyAsThePerson::class) !== [];
    }

    private static function speaksForAPerson(): bool
    {
        $member = Auth::user();

        return $member instanceof Member && ! $member->isAiAccount();
    }

    /** @param  list<string>  $abilities */
    private static function tokenCarries(array $abilities): bool
    {
        $member = Auth::user();

        return $member instanceof Member && array_all($abilities, fn (string $ability): bool => $member->tokenCan($ability));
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

    /**
     * Refused rather than ignored, as what is posted without the pictures its caller meant to attach is
     * announced all the same; only absent, null and [] read as "no pictures".
     *
     * @throws ValidationException
     */
    protected static function refuseImages(Request $request): void
    {
        if (! in_array($request->get('images'), [null, []], true)) {
            throw ValidationException::withMessages(['images' => ['This tool does not take pictures: post the text alone.']]);
        }
    }

    protected function refused(): Response
    {
        return Response::error(static::REFUSED);
    }
}
