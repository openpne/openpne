<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * `mcp:read` gates the endpoint; `mcp:write` is asked again inside each tool that writes; `mcp:member`
 * is what a grant from before the everyday operations lacks, so an update widens no connection.
 * See docs/internals/mcp.md, "Tokens and abilities".
 */
final class McpAbilities
{
    /** Stamped on every token minted for this endpoint, so a revocation can leave other tokens alone. */
    public const TOKEN_NAME = 'mcp';

    public const READ = 'mcp:read';

    public const WRITE = 'mcp:write';

    public const MEMBER = 'mcp:member';

    /** @return list<string> what every new token and connection carries */
    public static function granted(bool $readOnly): array
    {
        return $readOnly ? [self::READ, self::MEMBER] : [self::READ, self::WRITE, self::MEMBER];
    }

    /** @param  array<int, string>  $abilities */
    public static function isOlderGrant(array $abilities): bool
    {
        return array_intersect(['*', self::MEMBER], $abilities) === [];
    }
}
