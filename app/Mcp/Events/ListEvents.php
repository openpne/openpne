<?php

declare(strict_types=1);

namespace App\Mcp\Events;

use App\Features\AiAccount\Calls\CallEvent;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

final class ListEvents extends EventsMethod
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, ['events' => self::isOffered(self::member()) ? [CallEvent::descriptor()] : []]);
    }
}
