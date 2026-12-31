<?php

declare(strict_types=1);

namespace App\Mcp\Events;

use App\Features\AiAccount\ActorLock;
use App\Features\AiAccount\Calls\CallCredential;
use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Models\AiCall;
use App\Models\AiCallDestination;
use App\Models\Member;
use App\Outbound\OutboundException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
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
        $mode = is_array($delivery) ? ($delivery['mode'] ?? null) : null;

        if ($mode !== null && $mode !== 'webhook') {
            throw self::error($request, self::UNSUPPORTED, 'Only webhook takes a subscription; poll with events/poll.');
        }
        if ($mode === null || ! is_string($url) || ! str_starts_with($url, 'https://') || strlen($url) > 2048 || ! is_string($secret) || ! CallSender::isSecret($secret)) {
            throw self::error($request, ErrorCode::INVALID_PARAMS->value, 'delivery needs mode webhook, an https url, and a secret you choose, made of whsec_ and the base64 of 24 to 64 bytes.');
        }

        $cursor = self::cursor($request);

        $known = self::find($member, $url);
        $trusted = $known !== null && $known->secret === $secret && $known->isListening();
        if (! $trusted) {
            // Asked here too, so that nobody is dialled for one that cannot be kept.
            $this->makeRoom($request, $member, $known);
            $this->confirm($request, $url, $secret);
        }

        $asked = $request->get('ttlMs');
        $granted = now()->addMilliseconds(is_int($asked) ? min(self::LONGEST_MS, max(self::SHORTEST_MS, $asked)) : self::LONGEST_MS);

        // The receiver had seconds to answer in: another request for the same address, or the end of this connection, may have come between.
        $subscription = DB::transaction(function () use ($request, $member, $url, $secret, $granted, $trusted): AiCallDestination {
            if (ActorLock::acquire((int) $member->getKey()) === null) {
                throw self::error($request, self::NOT_FOUND, 'This connection has ended.');
            }
            $subscription = self::find($member, $url);
            if ($subscription === null) {
                $this->makeRoom($request, $member, null);
                $subscription = new AiCallDestination(['member_id' => $member->getKey(), 'kind' => DestinationKind::Subscription, 'url' => $url]);
            }
            $subscription->fill([
                'secret' => $secret, 'credential' => CallCredential::current($member), 'expires_at' => $granted,
                ...($trusted ? [] : ['paused_at' => null, 'failures' => 0, 'failed_at' => null]),
            ]);
            $subscription->save();

            return $subscription;
        });
        // Asked once it can be seen: whoever ends the connection from here on deletes it.
        if (! CallCredential::isLive($subscription)) {
            $subscription->delete();
            throw self::error($request, self::NOT_FOUND, 'This connection has ended.');
        }

        return JsonRpcResponse::result($request->id, [
            'id' => 'sub_'.$subscription->getKey(),
            'refreshBefore' => $granted->toIso8601String(),
            'cursor' => (string) (int) AiCall::where('member_id', $member->getKey())->max('id'),
            'truncated' => $cursor !== null && self::hasMissed($subscription, $cursor),
        ]);
    }

    /** Whether something the client has not seen was not sent to it either; events/poll still has it. */
    private static function hasMissed(AiCallDestination $subscription, int $cursor): bool
    {
        return AiCall::where('member_id', $subscription->member_id)->whereNull('held')->where('id', '>', $cursor)
            ->whereDoesntHave('deliveries', fn ($sent) => $sent->where('ai_call_destination_id', $subscription->getKey())->whereNull('given_up_at'))
            ->exists();
    }

    private function makeRoom(JsonRpcRequest $request, Member $member, ?AiCallDestination $known): void
    {
        $others = self::of($member)->except([$known?->getKey()]);
        [$live, $over] = $others->partition(fn (AiCallDestination $one): bool => $one->expires_at?->isFuture() && $one->isReadable() && CallCredential::isLive($one));
        AiCallDestination::whereKey($over->modelKeys())->delete();
        if ($known === null && $live->count() >= self::MOST) {
            throw self::error($request, self::EXHAUSTED, 'This AI account has as many subscriptions as it may.', ['limit' => 'subscriptions', 'max' => self::MOST]);
        }
    }

    private function confirm(JsonRpcRequest $request, string $url, #[\SensitiveParameter] string $secret): void
    {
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
        return self::of($member)->first(fn (AiCallDestination $known): bool => $known->isReadable() && $known->url === $url);
    }

    /** @return Collection<int, AiCallDestination> read as they are now, also in a transaction that began before the last one came */
    private static function of(Member $member): Collection
    {
        return AiCallDestination::with('member')->where('member_id', $member->getKey())->where('kind', DestinationKind::Subscription)->lockForUpdate()->get();
    }
}
