<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Features\AiAccount\Calls\CallCredential;
use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Features\AiAccount\TokenActorEligibility;
use App\Models\AiCallDelivery;
use App\Models\AiCallDestination;
use App\Outbound\OutboundException;
use App\Support\Feature;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Tells one destination of one call, and tries again when that may help (docs/internals/ai-calls.md, "A receiver that is slow or gone"). */
class DeliverAiCall implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    private const TRIES = 3;

    private const AGAIN_AFTER_SECONDS = 60;

    /** Calls in a row that did not get through before the destination is paused. */
    public const PAUSED_AFTER = 10;

    /** Counted on the row, so the queue's own count must not end it first. */
    public int $tries = 10;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(CallSender $sender): void
    {
        $delivery = AiCallDelivery::with(['call.caller', 'destination.member'])->find($this->deliveryId);

        if ($delivery === null || $delivery->delivered_at !== null || $delivery->given_up_at !== null) {
            return;
        }

        $destination = $delivery->destination;

        // What held when it was queued may not any more.
        if (! Feature::Mcp->enabled() || ! $destination->isListening()
            || ! TokenActorEligibility::permits($destination->member) || ! CallCredential::isLive($destination)) {
            $delivery->update(['given_up_at' => now(), 'result' => 'ended']);

            return;
        }

        $attempt = $delivery->attempts + 1;

        // One that has just failed is not dialled again for the next call: each try may hold this process for seconds.
        if ($destination->failed_at?->gt(now()->subSeconds(self::AGAIN_AFTER_SECONDS - 5))) {
            $this->notDelivered($delivery, $destination, $attempt, 'waiting', again: true, dialled: false);

            return;
        }

        try {
            $status = $sender->send($destination, $delivery->call)->status;
        } catch (OutboundException $e) {
            // A Claude task starts a run for every request, so one that may have arrived is not sent twice.
            $this->notDelivered($delivery, $destination, $attempt, $e->isBlocked() ? 'refused' : 'no-answer', again: ! $e->isBlocked() && $destination->kind !== DestinationKind::ClaudeTask);

            return;
        }

        if ($status >= 200 && $status < 300) {
            $delivery->update(['attempts' => $attempt, 'delivered_at' => now(), 'result' => (string) $status]);
            $destination->update(['failures' => 0, 'failed_at' => null]);

            return;
        }

        $this->notDelivered($delivery, $destination, $attempt, (string) $status, again: $status === 429 || $status >= 500);

        // Gone, in so many words.
        if ($status === 410) {
            $destination->update(['paused_at' => now()]);
        }
    }

    private function notDelivered(AiCallDelivery $delivery, AiCallDestination $destination, int $attempt, string $result, bool $again, bool $dialled = true): void
    {
        $again = $again && $attempt < self::TRIES;
        $delivery->update(['attempts' => $attempt, 'result' => $result, 'given_up_at' => $again ? null : now()]);

        if ($dialled) {
            $destination->failed_at = now();
        }
        if (! $again) {
            $destination->failures++;
            $destination->paused_at = $destination->failures >= self::PAUSED_AFTER ? now() : null;
        }
        $destination->save();

        if ($again) {
            $this->release(self::AGAIN_AFTER_SECONDS);
        }
    }
}
