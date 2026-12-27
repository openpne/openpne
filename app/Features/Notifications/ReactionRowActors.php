<?php

declare(strict_types=1);

namespace App\Features\Notifications;

use App\Features\Block\BlockLookup;
use App\Features\Reactions\Notifications\ReactedContent;
use App\Models\Member;
use App\Models\Reaction;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\Reactions\ReactionReceivedNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decides once per page who a reaction row names and how many others it counts, so the sentence, the
 * avatar and the name beside it cannot disagree (docs/internals/notifications.md, "Reaction rows").
 */
final class ReactionRowActors
{
    /**
     * @param  Collection<int, DatabaseNotification>  $rows
     * @return array<string, array{actorId: ?int, others: int, hidden: bool}> keyed by row id, reaction rows only
     */
    public static function resolve(Collection $rows): array
    {
        $rows = $rows->filter(static fn (DatabaseNotification $row): bool => ($row->data['kind'] ?? null) === ReactionReceivedNotification::KIND);
        if ($rows->isEmpty()) {
            return [];
        }

        $recipients = Member::findMany($rows->pluck('notifiable_id')->unique()->values())->keyBy(static fn (Member $m): int => (int) $m->getKey());

        /** @var array<string, string> $viewable row id => content key */
        $viewable = [];
        foreach ($rows as $row) {
            $recipient = $recipients->get((int) $row->notifiable_id);
            $content = ReactedContent::find((string) ($row->data['reactable_type'] ?? ''), (int) ($row->data['reactable_id'] ?? 0));
            if ($recipient !== null && $content !== null && $content->canView($recipient)) {
                $viewable[$row->getKey()] = self::contentKey($row->data['reactable_type'], $row->data['reactable_id']);
            }
        }

        $latestByContent = self::latestReactionPerMember($rows->filter(static fn (DatabaseNotification $row): bool => isset($viewable[$row->getKey()])));

        $blocked = self::blockedPairs($recipients);

        $out = [];
        foreach ($rows as $row) {
            $recipientId = (int) $row->notifiable_id;
            $counted = [];
            if (isset($viewable[$row->getKey()])) {
                foreach ($latestByContent[$viewable[$row->getKey()]] ?? [] as $memberId => $reactionId) {
                    if ($memberId !== $recipientId && ! isset($blocked[$recipientId][$memberId])) {
                        $counted[$memberId] = $reactionId;
                    }
                }
            }

            if ($counted !== []) {
                arsort($counted);
                $out[$row->getKey()] = ['actorId' => (int) array_key_first($counted), 'others' => count($counted) - 1, 'hidden' => false];

                continue;
            }

            $reactorId = (int) ($row->data['reactor_id'] ?? 0);
            $hidden = isset($blocked[$recipientId][$reactorId]);
            $out[$row->getKey()] = ['actorId' => $hidden ? null : $reactorId, 'others' => 0, 'hidden' => $hidden];
        }

        return $out;
    }

    /**
     * @param  Collection<int, DatabaseNotification>  $rows
     * @return array<string, array<int, int>> content key => member id => that member's newest reaction id
     */
    private static function latestReactionPerMember(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $pairs = $rows->map(static fn (DatabaseNotification $row): array => [(string) $row->data['reactable_type'], (int) $row->data['reactable_id']])
            ->unique(static fn (array $pair): string => self::contentKey(...$pair));

        $tally = Reaction::query()
            ->where(static function ($query) use ($pairs): void {
                foreach ($pairs as [$type, $id]) {
                    $query->orWhere(static fn ($q) => $q->where('reactable_type', $type)->where('reactable_id', $id));
                }
            })
            ->groupBy('reactable_type', 'reactable_id', 'member_id')
            ->get(['reactable_type', 'reactable_id', 'member_id', DB::raw('MAX(id) AS latest_id')]);

        $out = [];
        foreach ($tally as $row) {
            $out[self::contentKey($row->reactable_type, $row->reactable_id)][(int) $row->member_id] = (int) $row->getAttribute('latest_id');
        }

        return $out;
    }

    /**
     * Either direction counts, as everywhere a block hides a member. Bound by the recipients alone, so the
     * number of reactors on a page never reaches the driver's bind limit (docs/internals/runtime.md, "Bound parameters").
     *
     * @param  Collection<int, Member>  $recipients
     * @return array<int, array<int, true>> recipient id => member id
     */
    private static function blockedPairs(Collection $recipients): array
    {
        $out = [];

        // A block reaches an AI account through its owner on both sides, so each recipient is asked
        // about under their own id and their owner's. Among the accounts of one owner only the row itself counts
        // (BlockLookup::idsBlockingAs).
        /** @var array<int, list<int>> $recipientsById */
        $recipientsById = [];
        $ownerIds = [];
        foreach ($recipients as $recipientId => $recipient) {
            $ownerIds[$recipientId] = BlockLookup::ownerIdOf($recipient);
            foreach (BlockLookup::idsBlockedAs($recipient) as $id) {
                $recipientsById[$id][] = $recipientId;
            }
        }
        $ids = array_keys($recipientsById);

        $made = DB::table('member_blocks')->whereIn('blocker_id', $ids);
        $madeOnAiAccounts = $made->clone()->join('members', 'members.owner_member_id', '=', 'member_blocks.blocked_id')
            ->get(['member_blocks.blocker_id', 'members.id as blocked_id']);
        $madeDirectly = $made->join('members', 'members.id', '=', 'member_blocks.blocked_id')
            ->get(['member_blocks.blocker_id', 'member_blocks.blocked_id', 'members.owner_member_id']);
        foreach ($madeDirectly->concat($madeOnAiAccounts) as $block) {
            foreach ($recipientsById[(int) $block->blocker_id] as $recipientId) {
                $ownersRow = (int) $block->blocker_id !== $recipientId;
                if ($ownersRow && (int) ($block->owner_member_id ?? 0) === $ownerIds[$recipientId]) {
                    continue;
                }
                $out[$recipientId][(int) $block->blocked_id] = true;
            }
        }

        $received = DB::table('member_blocks')->whereIn('blocked_id', $ids);
        $receivedFromAiAccounts = $received->clone()->join('members', 'members.owner_member_id', '=', 'member_blocks.blocker_id')
            ->get(['members.id as blocker_id', 'member_blocks.blocked_id', 'members.owner_member_id']);
        foreach ($received->get(['blocker_id', 'blocked_id'])->concat($receivedFromAiAccounts) as $block) {
            foreach ($recipientsById[(int) $block->blocked_id] as $recipientId) {
                if (isset($block->owner_member_id) && (int) $block->owner_member_id === $ownerIds[$recipientId]) {
                    continue;
                }
                $out[$recipientId][(int) $block->blocker_id] = true;
            }
        }

        return $out;
    }

    private static function contentKey(mixed $type, mixed $id): string
    {
        return $type.':'.$id;
    }
}
