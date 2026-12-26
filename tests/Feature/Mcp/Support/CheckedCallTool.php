<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\Support;

use App\Features\Polls\Queries\PollReader;
use Generator;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/** Records rather than throws: on the HTTP path the server turns an exception raised here into an error answer. */
final class CheckedCallTool extends CallTool
{
    /** @var array<string, class-string<Tool>> by name, as going through all of them again for each call took a third of it */
    private static array $tools = [];

    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        // Scoped to a request, which each call is one of; the container under test outlives it.
        app()->forgetInstance(PollReader::class);

        $response = parent::handle($request, $context);

        $result = $response instanceof JsonRpcResponse ? ($response->toArray()['result'] ?? null) : null;

        if (is_array($result)) {
            $name = $request->params['name'];
            self::$tools[$name] ??= $context->tools()->first(fn (Tool $tool): bool => $tool->name() === $name)::class;
            OutputSchemaCheck::inspect(app(self::$tools[$name]), $result);
        }

        return $response;
    }
}
