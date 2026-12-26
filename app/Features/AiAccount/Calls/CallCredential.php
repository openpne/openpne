<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Calls;

use App\Mcp\McpAbilities;
use App\Mcp\OAuth\Connections;
use App\Models\AiCallDestination;
use App\Models\Member;
use App\Models\Vendor\PersonalAccessToken;

/** Ties what an MCP client asked for to the connection it asked with, so that ending the one ends the other. */
final class CallCredential
{
    public static function current(Member $member): string
    {
        $token = $member->currentAccessToken();

        return $token instanceof PersonalAccessToken
            ? 'token:'.$token->getKey()
            // A refresh replaces the token every hour; the client stays.
            : self::ofClient((string) $token->oauth_client_id);
    }

    public static function ofClient(string $clientId): string
    {
        return 'client:'.$clientId;
    }

    public static function isLive(AiCallDestination $destination): bool
    {
        if ($destination->credential === null) {
            return true;
        }
        [$kind, $id] = explode(':', $destination->credential, 2);

        return $kind === 'token'
            ? $destination->member->tokens()->whereKey($id)->exists()
            : Connections::reaches($destination->member, $id, McpAbilities::MEMBER);
    }
}
