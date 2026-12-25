<?php

declare(strict_types=1);

namespace App\Mcp\Events;

use App\Features\AiAccount\Calls\CallEvent;
use App\Models\AiCall;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/** For a client that cannot be reached from outside, and a site that cannot reach out: one short request each time. */
final class PollEvents extends EventsMethod
{
    private const PAGE = 20;

    private const AGAIN_AFTER_MS = 15_000;

    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $member = self::subscriber($request);
        $cursor = $request->get('cursor');
        if ($cursor !== null && (! is_string($cursor) || ! ctype_digit($cursor) || strlen($cursor) > 18)) {
            throw self::error($request, ErrorCode::INVALID_PARAMS->value, 'That cursor does not read: start again with null.');
        }

        $calls = AiCall::where('member_id', $member->getKey());
        $last = (int) $calls->clone()->max('id');
        if ($cursor === null) {
            return self::page($request, [], $last, false);
        }

        $most = min(self::PAGE, max(1, (int) $request->get('maxEvents', self::PAGE)));
        $oldest = is_int($request->get('maxAgeMs')) ? now()->subMilliseconds($request->get('maxAgeMs')) : null;
        $rows = $calls->with('caller')->whereNull('held')->where('id', '>', (int) $cursor)
            ->when($oldest, fn ($query) => $query->where('created_at', '>=', $oldest))
            ->orderBy('id')->limit($most + 1)->get();
        $more = $rows->count() > $most;
        $rows = $rows->take($most);

        return self::page($request, $rows->map(CallEvent::occurrence(...))->all(), $more ? (int) $rows->last()->getKey() : max((int) $cursor, $last), $more);
    }

    /** @param  list<array<string, mixed>>  $events */
    private static function page(JsonRpcRequest $request, array $events, int $cursor, bool $more): JsonRpcResponse
    {
        return JsonRpcResponse::result($request->id, [
            // An occurrence carries its cursor only where it is delivered by itself.
            'events' => array_map(fn (array $event): array => array_diff_key($event, ['cursor' => 0]), $events),
            'cursor' => (string) $cursor,
            'truncated' => false,
            'hasMore' => $more,
            'nextPollMs' => self::AGAIN_AFTER_MS,
        ]);
    }
}
