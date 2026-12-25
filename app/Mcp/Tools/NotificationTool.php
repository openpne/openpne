<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Notifications\DirectMessage\DirectMessageReceivedNotification;

abstract class NotificationTool extends McpTool
{
    /**
     * A notification of a direct message quotes it, so a token kept from the messages is not shown the row either.
     *
     * @return list<class-string>
     */
    protected static function leftOut(): array
    {
        return self::tokenReachesMessages() ? [] : [DirectMessageReceivedNotification::class];
    }
}
