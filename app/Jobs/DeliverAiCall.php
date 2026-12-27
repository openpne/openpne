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
use App\Outbound\WaitAllowance;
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

    /** Then it is too late to answer. By then the program has most likely asked by itself, or its owner has looked. */
    private const WAITS_AT_MOST_MINUTES = 60;

    /** Counted on the row, so the queue's own count must not end it first: it also counts the waits. */
    public int $tries = 100;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(CallSender $sender): void
    {
        $delivery = AiCallDelivery::with(['call.caller', 'destination.member'])->find($this->deliveryId);

        if ($delivery === null || $delivery->delivered_at !== null || $delivery->given_up_at !== null) {
            return;
        }

        $destination = $delivery->destination;

        if (! CallCredential::isLive($destination)) {
            // The connection it was asked for with is over. Made anew, it has to ask anew.
            $destination->delete();

            return;
        }

        // What held when it was queued may not any more.
        if (! Feature::Mcp->enabled() || ! $destination->isListening() || ! $destination->isReadable()
            || ! TokenActorEligibility::permits($destination->member)) {
            $delivery->update(['given_up_at' => now(), 'result' => 'ended']);

            return;
        }

        // The process that sent it was stopped before it knew the answer.
        $unknown = $delivery->attempts > 0 && $delivery->result === null;
        if ($delivery->attempts >= self::TRIES || ($unknown && $destination->kind === DestinationKind::ClaudeTask)) {
            $this->notDelivered($delivery, $destination, 'no-answer', again: false);

            return;
        }

        // One that has just failed is not dialled again for the next call: each try may hold this process for seconds.
        $free = $destination->failed_at?->addSeconds(self::AGAIN_AFTER_SECONDS);
        if ($free?->isFuture()) {
            $this->wait($delivery, (int) ceil(now()->diffInSeconds($free)));

            return;
        }

        // By the owner, who has several accounts and each of them several receivers. Without a worker the calls hold up no mail.
        $allowance = WaitAllowance::holdsUpMails() ? WaitAllowance::callsFor((int) $destination->member->owner_member_id) : null;
        if ($allowance?->isSpent()) {
            $this->wait($delivery, $allowance->secondsUntilRenewed());

            return;
        }

        // Before it is sent: a process stopped in the middle must not start a Claude task a second time.
        $delivery->update(['attempts' => $delivery->attempts + 1, 'result' => null]);

        $begun = microtime(true);
        try {
            $status = $sender->send($destination, $delivery->call)->status;
        } catch (OutboundException $e) {
            $this->notDelivered($delivery, $destination, $e->isBlocked() ? 'refused' : 'no-answer', again: ! $e->isBlocked() && $destination->kind !== DestinationKind::ClaudeTask);

            return;
        } finally {
            $allowance?->spend(microtime(true) - $begun);
        }

        if ($status >= 200 && $status < 300) {
            $delivery->update(['delivered_at' => now(), 'result' => (string) $status]);
            $destination->update(['failures' => 0, 'failed_at' => null]);

            return;
        }

        $this->notDelivered($delivery, $destination, (string) $status, again: match ($destination->kind) {
            // Every request starts a run, so only what was plainly turned away is sent again.
            DestinationKind::ClaudeTask => in_array($status, [429, 503], true),
            default => $status === 429 || $status >= 500,
        });

        // Gone, in so many words.
        if ($status === 410) {
            $destination->update(['paused_at' => now()]);
        }
    }

    /** Not a try: it was not sent, and says nothing about the destination. */
    private function wait(AiCallDelivery $delivery, int $seconds): void
    {
        $late = $delivery->call->created_at->lt(now()->subMinutes(self::WAITS_AT_MOST_MINUTES));
        $delivery->update(['result' => $delivery->result ?? 'waiting', 'given_up_at' => $late ? now() : null]);

        if (! $late) {
            $this->release(max(1, $seconds));
        }
    }

    private function notDelivered(AiCallDelivery $delivery, AiCallDestination $destination, string $result, bool $again): void
    {
        $again = $again && $delivery->attempts < self::TRIES;
        $delivery->update(['result' => $result, 'given_up_at' => $again ? null : now()]);

        $destination->failed_at = now();
        if (! $again && ++$destination->failures >= self::PAUSED_AFTER) {
            $destination->paused_at = now();
        }
        $destination->save();

        if ($again) {
            $this->release(self::AGAIN_AFTER_SECONDS);
        }
    }
}
