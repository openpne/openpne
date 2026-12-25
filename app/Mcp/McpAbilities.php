<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\OAuth\TokenController;
use App\Models\Member;

/**
 * `mcp:read` gates the endpoint; `mcp:write` is asked again inside each tool that writes; `mcp:member`
 * is what a grant from before the everyday operations lacks, so an update widens no connection;
 * `mcp:messages` is what a grant since then needs to reach the direct messages.
 * See docs/internals/mcp.md, "Tokens and abilities".
 */
final class McpAbilities
{
    /** Stamped on every token minted for this endpoint, so a revocation can leave other tokens alone. */
    public const TOKEN_NAME = 'mcp';

    public const READ = 'mcp:read';

    public const WRITE = 'mcp:write';

    public const MEMBER = 'mcp:member';

    public const MESSAGES = 'mcp:messages';

    /** @return list<string> what a new token or connection carries */
    public static function granted(bool $readOnly, bool $messages = true): array
    {
        return [self::READ, ...($readOnly ? [] : [self::WRITE]), self::MEMBER, ...($messages ? [self::MESSAGES] : [])];
    }

    /**
     * A grant from before the choice was offered had them, and keeps them. A client cannot make a newer one look older
     * ({@see TokenController}).
     */
    public static function reachesMessages(Member $member): bool
    {
        // What is written to an AI account is written to an AI.
        return $member->isAiAccount() || $member->tokenCan(self::MESSAGES) || ! $member->tokenCan(self::MEMBER);
    }

    /** @param  array<int, string>  $abilities  as a token's row holds them */
    public static function leavesMessagesOut(array $abilities): bool
    {
        return in_array(self::MEMBER, $abilities, true) && ! in_array(self::MESSAGES, $abilities, true);
    }

    /** @param  array<int, string>  $abilities */
    public static function isOlderGrant(array $abilities): bool
    {
        return array_intersect(['*', self::MEMBER], $abilities) === [];
    }
}
