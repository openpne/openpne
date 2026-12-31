<?php

declare(strict_types=1);

namespace App\Mcp\Events;

use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

final class UnsubscribeFromEvents extends EventsMethod
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $member = self::subscriber($request);
        $url = $request->get('delivery')['url'] ?? null;
        if (! is_string($url)) {
            throw self::error($request, ErrorCode::INVALID_PARAMS->value, 'delivery.url is missing: the address you subscribed with.');
        }
        $subscription = SubscribeToEvents::find($member, $url);
        if ($subscription === null) {
            throw self::error($request, self::NOT_FOUND, 'No such subscription.');
        }
        $subscription->delete();

        return JsonRpcResponse::result($request->id, []);
    }
}
