<?php

declare(strict_types=1);

namespace App\Mcp\Events;

use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

final class UnsubscribeFromEvents extends EventsMethod
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $url = $request->get('delivery')['url'] ?? null;
        $subscription = is_string($url) ? SubscribeToEvents::find(self::subscriber($request), $url) : null;
        if ($subscription === null) {
            throw self::error($request, self::NOT_FOUND, 'No such subscription.');
        }
        $subscription->delete();

        return JsonRpcResponse::result($request->id, []);
    }
}
