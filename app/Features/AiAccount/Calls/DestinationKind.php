<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Calls;

enum DestinationKind: string
{
    /** A scheduled task of Claude started through its API trigger, at one fixed host. */
    case ClaudeTask = 'claude-task';
    /** A receiver of the owner's own. */
    case Webhook = 'webhook';
    /** One an MCP client asked for itself (events/subscribe). */
    case Subscription = 'subscription';

    /** The two an owner sets on the account's page, of which there is one at a time. */
    public static function ownersOwn(): array
    {
        return [self::ClaudeTask, self::Webhook];
    }
}
