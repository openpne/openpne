<?php

namespace App\Features\DirectMessage\Queries;

use App\Features\DirectMessage\ConversationCursor;
use App\Features\DirectMessage\ConversationPage;
use App\Features\DirectMessage\ConversationScope;
use App\Models\DirectMessage;
use App\Models\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Paged by the `(created_at, id)` keyset, written out rather than as a row constructor
 * (docs/internals/ordering.md, "Keyset and offset"). No per-row authorization:
 * `ConversationScope` already answered who may see each row, so the cost does not grow with the page.
 */
class ConversationMessages
{
    /** Not client-controlled. */
    public const PER_PAGE = 50;

    public const CONTEXT = 10;

    public function latest(Member $viewer, ?Member $counterpart): ConversationPage
    {
        return $this->backwardsFrom($viewer, $counterpart, null);
    }

    public function before(Member $viewer, ?Member $counterpart, ConversationCursor $cursor): ConversationPage
    {
        return $this->backwardsFrom($viewer, $counterpart, $cursor);
    }

    /**
     * Capped like any other page, so a tab left open behind a busy conversation catches up one page
     * per poll rather than in one unbounded read.
     */
    public function after(Member $viewer, ?Member $counterpart, ConversationCursor $cursor): ConversationPage
    {
        $rows = $this->forwardFrom($viewer, $counterpart, $cursor);

        // Older rows are by definition already held by whoever is polling.
        return new ConversationPage(
            $rows->take(self::PER_PAGE)->values(),
            hasOlder: false,
            hasNewer: $rows->count() > self::PER_PAGE,
        );
    }

    /**
     * One contiguous slice, so the client can replace its list with it rather than end up holding
     * two halves with a hole between them.
     */
    public function around(Member $viewer, ?Member $counterpart, ConversationCursor $cursor): ConversationPage
    {
        $read = $this->read($viewer, $counterpart, 'desc', self::CONTEXT + 1, $cursor, '<=');

        $after = $this->forwardFrom($viewer, $counterpart, $cursor);

        return new ConversationPage(
            $read->take(self::CONTEXT)->reverse()->values()->concat($after->take(self::PER_PAGE))->values(),
            hasOlder: $read->count() > self::CONTEXT,
            hasNewer: $after->count() > self::PER_PAGE,
        );
    }

    /**
     * One row over the cap, so the caller can tell a full page from an exhausted one.
     *
     * @return Collection<int, DirectMessage>
     */
    private function forwardFrom(Member $viewer, ?Member $counterpart, ConversationCursor $cursor): Collection
    {
        return $this->read($viewer, $counterpart, 'asc', self::PER_PAGE + 1, $cursor, '>');
    }

    /**
     * Read descending so the LIMIT takes the newest rows, then reversed for display; one extra row
     * answers whether anything remains further back.
     */
    private function backwardsFrom(Member $viewer, ?Member $counterpart, ?ConversationCursor $cursor): ConversationPage
    {
        $rows = $this->read($viewer, $counterpart, 'desc', self::PER_PAGE + 1, $cursor, '<');

        return new ConversationPage($rows->take(self::PER_PAGE)->reverse()->values(), $rows->count() > self::PER_PAGE);
    }

    /**
     * The first rows of the conversation in the order asked for: as many of each arm, then of the two together.
     *
     * @param  'asc'|'desc'  $direction
     * @param  '<'|'<='|'>'  $beyond  how the rows lie to the cursor
     * @return Collection<int, DirectMessage>
     */
    private function read(Member $viewer, ?Member $counterpart, string $direction, int $limit, ?ConversationCursor $cursor, string $beyond): Collection
    {
        $rows = new EloquentCollection;
        foreach (ConversationScope::arms(fn () => DirectMessage::query(), $viewer, $counterpart) as $arm) {
            if ($cursor !== null) {
                // The first bound adds no condition; it is the one an index range starts from.
                $arm->where('created_at', $beyond === '>' ? '>=' : '<=', $cursor->at)
                    ->where(fn (Builder $within) => $within
                        ->where('created_at', $beyond === '>' ? '>' : '<', $cursor->at)
                        ->orWhere('id', $beyond, $cursor->id));
            }

            $rows = $rows->concat($arm->orderBy('created_at', $direction)->orderBy('id', $direction)->limit($limit)->get());
        }

        return $rows
            // As stored: parsed, a time inside a daylight-saving gap would come an hour later.
            ->sortBy([
                fn (DirectMessage $a, DirectMessage $b): int => ($a->getRawOriginal('created_at') <=> $b->getRawOriginal('created_at')
                    ?: $a->getKey() <=> $b->getKey()) * ($direction === 'asc' ? 1 : -1),
            ])
            ->take($limit)
            ->values()
            ->load('sender.avatar.file', 'files.file', 'pictureSticker.file');
    }
}
