<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Per-minute defaults of the config/openpne.php throttles that docs/mcp-tools.md also prints, so the
 * printed figure cannot drift from the fallback.
 */
final class ThrottleDefaults
{
    public const MCP = 60;

    public const MCP_IP = 60;

    public const POSTING = 30;

    public const REACTION = 60;

    public const SEARCH = 30;

    public const DIRECT_MESSAGE = 10;
}
