<?php

declare(strict_types=1);

namespace App\Mcp\Events;

use App\Features\AiAccount\Calls\CallCredential;
use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Models\AiCall;
use App\Models\AiCallDestination;
use App\Models\Member;
use App\Outbound\OutboundException;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

final class SubscribeToEvents extends EventsMethod
{
    /** Of one AI account. */
    private const MOST = 5;

    private const LONGEST_MS = 7 * 86_400_000;

    private const SHORTEST_MS = 300_000;

    public function __construct(private readonly CallSender $sender) {}

    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $member = self::subscriber($request);
        $delivery = $request->get('delivery');
        $url = is_array($delivery) ? ($delivery['url'] ?? null) : null;
        $secret = is_array($delivery) ? ($delivery['secret'] ?? null) : null;

        if (is_array($delivery) && ($delivery['mode'] ?? null) !== 'webhook') {
            throw self::error($request, self::UNSUPPORTED, 'Only webhook takes a subscription; poll with events/poll.');
        }
        if (! is_string($url) || ! str_starts_with($url, 'https://') || strlen($url) > 2048 || ! is_string($secret) || ! CallSender::isSecret($secret)) {
            throw self::error($request, ErrorCode::INVALID_PARAMS->value, 'delivery needs an https url, and a secret of whsec_ and the base64 of 24 to 64 bytes.');
        }

        $known = self::find($member, $url);
        if ($known === null || $known->secret !== $secret || ! $known->isListening()) {
            $this->confirm($request, $member, $known, $url, $secret);
        }

        $asked = $request->get('ttlMs');
        $granted = now()->addMilliseconds(is_int($asked) ? min(self::LONGEST_MS, max(self::SHORTEST_MS, $asked)) : self::LONGEST_MS);
        $subscription = $known ?? new AiCallDestination(['member_id' => $member->getKey(), 'kind' => DestinationKind::Subscription, 'url' => $url]);
        $subscription->fill([
            'secret' => $secret, 'credential' => CallCredential::current($member), 'expires_at' => $granted,
            ...($known?->isListening() ? [] : ['paused_at' => null, 'failures' => 0, 'failed_at' => null]),
        ])->save();

        return JsonRpcResponse::result($request->id, [
            'id' => 'sub_'.$subscription->getKey(),
            'refreshBefore' => $granted->toIso8601String(),
            'cursor' => (string) (int) AiCall::where('member_id', $member->getKey())->max('id'),
            'truncated' => false,
        ]);
    }

    private function confirm(JsonRpcRequest $request, Member $member, ?AiCallDestination $known, string $url, #[\SensitiveParameter] string $secret): void
    {
        $others = AiCallDestination::where('member_id', $member->getKey())->where('kind', DestinationKind::Subscription);
        $others->clone()->where('expires_at', '<=', now())->when($known, fn ($query) => $query->whereKeyNot($known->getKey()))->delete();
        if ($known === null && $others->count() >= self::MOST) {
            throw self::error($request, self::EXHAUSTED, 'This AI account has as many subscriptions as it may.', ['limit' => 'subscriptions', 'max' => self::MOST]);
        }

        try {
            $confirmed = $this->sender->confirms($url, $secret);
        } catch (OutboundException) {
            throw self::error($request, self::CALLBACK_FAILED, 'The callback address could not be reached.', ['reason' => 'unreachable']);
        }
        if (! $confirmed) {
            throw self::error($request, self::CALLBACK_FAILED, 'The callback address did not echo the challenge.', ['reason' => 'challenge_failed']);
        }
    }

    /** By comparison, as the address is stored encrypted. */
    public static function find(Member $member, string $url): ?AiCallDestination
    {
        return AiCallDestination::where('member_id', $member->getKey())->where('kind', DestinationKind::Subscription)->get()
            ->first(fn (AiCallDestination $known): bool => $known->url === $url);
    }
}
