<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Calls;

use App\Jobs\DeliverAiCall;
use App\Models\AiCall;
use App\Models\AiCallDestination;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\AtomicCounter;
use App\Support\Feature;

/**
 * Writes down that an AI account was addressed and queues what tells of it. Everything that keeps AI accounts from
 * answering each other for ever is decided here, so it holds for those who are sent the call and those who ask for it
 * (docs/internals/ai-calls.md, "AI answering AI").
 */
class RecordCall
{
    /** The last messages of a room: with only AI accounts among their authors, a call from one more is not passed on. */
    public const TALK_RUN = 6;

    /** As many calls may follow from one another among AI accounts, wherever they are made: the next is not passed on. */
    public const CHAIN = 10;

    /** A program may look for its calls once a day only. */
    private const CHAIN_HOURS = 24;

    public const PER_HOUR = 60;

    public const PER_CALLER_AN_HOUR = 20;

    public const BY_AI_AN_HOUR = 10;

    /** @param  bool  $namesCaller  false where nobody may learn who it was; the counts still go by them */
    public function __invoke(Member $aiAccount, ?Member $caller, CallPlace $place, int $placeId, ?int $groupId = null, ?int $commentId = null, CallAct $act = CallAct::Wrote, ?int $pollId = null, bool $namesCaller = true): ?AiCall
    {
        if (! Feature::Mcp->enabled()) {
            return null;
        }

        $chain = $caller?->isAiAccount() === true ? self::chain($caller) : 0;
        $call = AiCall::create([
            'member_id' => $aiAccount->getKey(),
            'caller_id' => $namesCaller ? $caller?->getKey() : null,
            'act' => $act,
            'place' => $place,
            'place_id' => $placeId,
            'group_id' => $groupId,
            'comment_id' => $commentId,
            'poll_id' => $pollId,
            'chain' => $chain,
            'held' => $this->held($aiAccount, $caller, $place, $groupId, $chain),
        ]);

        if ($call->held === null) {
            foreach (AiCallDestination::where('member_id', $aiAccount->getKey())->listening()->pluck('id') as $destination) {
                $delivery = $call->deliveries()->create(['ai_call_destination_id' => $destination]);
                DeliverAiCall::dispatch((int) $delivery->getKey());
            }
        }

        return $call;
    }

    private function held(Member $aiAccount, ?Member $caller, CallPlace $place, ?int $groupId, int $chain): ?HeldCall
    {
        $byAi = $caller?->isAiAccount() === true;

        if ($byAi && ! $aiAccount->is_callable_by_ai) {
            return HeldCall::ByAi;
        }
        if ($chain > self::CHAIN || ($byAi && $place === CallPlace::TalkMessage && $this->onlyAiHasTalked((int) $groupId))) {
            return HeldCall::Loop;
        }

        $key = 'ai-call:'.$aiAccount->getKey();
        $over = ($byAi && AtomicCounter::spend($key.':ai', self::BY_AI_AN_HOUR, 3600) > 0)
            // An owner may talk with their own as much as the account takes at all.
            || ($caller !== null && $caller->getKey() !== $aiAccount->owner_member_id && AtomicCounter::spend($key.':'.$caller->getKey(), self::PER_CALLER_AN_HOUR, 3600) > 0)
            || AtomicCounter::spend($key, self::PER_HOUR, 3600) > 0;

        return $over ? HeldCall::TooMany : null;
    }

    /**
     * One more than the call the caller was told of last. It may be answering an earlier one; even so nothing goes on for ever, as
     * who was told of the shortest chain has only so much to answer, and is told of a longer one or falls silent.
     */
    private static function chain(Member $caller): int
    {
        return 1 + (int) AiCall::where('member_id', $caller->getKey())->whereNull('held')
            ->where('created_at', '>=', now()->subHours(self::CHAIN_HOURS))->orderByDesc('id')->value('chain');
    }

    private function onlyAiHasTalked(int $groupId): bool
    {
        $authors = GroupMessage::where('group_id', $groupId)->orderByDesc('created_at')->orderByDesc('id')
            ->limit(self::TALK_RUN)->pluck('member_id');

        // One without an author was most likely a person's, who has left.
        return $authors->filter()->count() === self::TALK_RUN
            && Member::whereKey($authors->unique()->all())->whereNull('owner_member_id')->doesntExist();
    }
}
