<?php

declare(strict_types=1);

namespace App\Mcp\Events;

use App\Features\AiAccount\Calls\CallEvent;
use App\Mcp\McpAbilities;
use App\Models\Member;
use Illuminate\Support\Facades\Auth;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Server\Contracts\Method;
use Laravel\Mcp\Transport\JsonRpcRequest;

/**
 * What the four methods of MCP Events share (docs/internals/ai-calls.md, "MCP Events"). The only event is that the AI
 * account was called, so a person's own connection is offered none.
 */
abstract class EventsMethod implements Method
{
    public const EXTENSION = 'io.modelcontextprotocol/events';

    protected const NOT_FOUND = -32023;

    protected const EXHAUSTED = -32025;

    protected const UNSUPPORTED = -32026;

    protected const CALLBACK_FAILED = -32027;

    protected static function member(): Member
    {
        $member = Auth::user();
        assert($member instanceof Member);

        return $member;
    }

    protected static function isOffered(Member $member): bool
    {
        // As a tool added since the older grants: an update widens none of them.
        return $member->isAiAccount() && $member->tokenCan(McpAbilities::MEMBER);
    }

    /** The account, once the event the request names is one it has. */
    protected static function subscriber(JsonRpcRequest $request): Member
    {
        $member = self::member();
        if ($request->get('name') === null && self::isOffered($member)) {
            throw self::error($request, ErrorCode::INVALID_PARAMS->value, 'name is missing: '.CallEvent::NAME.'.');
        }
        if (! self::isOffered($member) || $request->get('name') !== CallEvent::NAME) {
            throw self::error($request, self::NOT_FOUND, 'No such event. See events/list.');
        }
        if (! in_array($request->get('arguments', []), [[], null], true)) {
            throw self::error($request, ErrorCode::INVALID_PARAMS->value, 'This event takes no arguments.');
        }

        return $member;
    }

    protected static function cursor(JsonRpcRequest $request): ?int
    {
        $cursor = $request->get('cursor');
        if ($cursor !== null && (! is_string($cursor) || ! ctype_digit($cursor) || strlen($cursor) > 18)) {
            throw self::error($request, ErrorCode::INVALID_PARAMS->value, 'That cursor does not read: start again with null.');
        }

        return $cursor === null ? null : (int) $cursor;
    }

    /** @param  array<string, mixed>|null  $data */
    protected static function error(JsonRpcRequest $request, int $code, string $message, ?array $data = null): JsonRpcException
    {
        return new JsonRpcException($message, $code, $request->id, $data);
    }
}
