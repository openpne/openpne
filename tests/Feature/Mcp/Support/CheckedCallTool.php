<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\Support;

use Generator;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/** Records rather than throws: on the HTTP path the server turns an exception raised here into an error answer. */
final class CheckedCallTool extends CallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $response = parent::handle($request, $context);

        $result = $response instanceof JsonRpcResponse ? ($response->toArray()['result'] ?? null) : null;

        if (is_array($result)) {
            $tool = $context->tools()->first(fn (Tool $tool): bool => $tool->name() === $request->params['name']);
            OutputSchemaCheck::inspect($tool, $result);
        }

        return $response;
    }
}
