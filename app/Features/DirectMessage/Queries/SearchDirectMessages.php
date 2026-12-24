<?php

declare(strict_types=1);

namespace App\Features\DirectMessage\Queries;

use App\Features\Search\Data\SearchPage;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use App\Support\Stream\StreamCursor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * The messages of all the reader's conversations that hold every term, in the subject or the body: the
 * union of what `ConversationScope` answers per counterpart, held to it by `ConversationListBeltTest`.
 *
 * Newest first by id, which here runs with the posting time: the index of what was received carries no
 * time, and an id is found without reading a message (docs/internals/search.md, "Messages are read from two sides").
 */
class SearchDirectMessages
{
    private const SENT_INDEX = 'direct_messages_sender_id_is_draft_sender_deleted_at_index';

    /**
     * @param  non-empty-list<string>  $terms  as SearchDiaries::terms() splits them
     * @param  int  $window  how many messages of each side one request reads, found or not
     * @return SearchPage<DirectMessage>
     */
    public function __invoke(Member $viewer, array $terms, ?StreamCursor $before, int $window, int $perPage): SearchPage
    {
        $beforeId = is_int($before?->id) ? $before->id : null;
        $edge = max(
            $this->edge($this->sent($viewer), 'id', $beforeId, $window),
            $this->edge($this->receipts($viewer), 'direct_message_id', $beforeId, $window),
        );

        // One row over the page on each side, so the two together tell a full page from the end.
        $ids = collect([
            // A message with no receipt sits in no conversation.
            $this->sent($viewer)->whereNull('sender_purged_at')->whereHas('recipients'),
            // IN rather than EXISTS: SQLite walks every message on the site for the latter. A second
            // receipt for one message does not repeat it either.
            DirectMessage::query()->where('is_draft', false)->whereIn('id', $this->receipts($viewer)->whereNull('recipient_purged_at')->select('direct_message_id')),
        ])
            ->flatMap(fn (Builder $side) => $this->matching($side, $terms)
                ->when($beforeId !== null, fn (Builder $q) => $q->where('id', '<', $beforeId))
                ->when($edge !== null, fn (Builder $q) => $q->where('id', '>=', $edge))
                ->orderByDesc('id')
                ->limit($perPage + 1)
                ->pluck('id'))
            ->unique()
            ->sortDesc()
            ->values();

        $rows = $this->rows($viewer, $ids->take($perPage)->all());
        if ($ids->count() > $perPage) {
            return new SearchPage($rows, StreamCursor::of($rows->last()), null);
        }
        if ($edge === null) {
            return new SearchPage($rows, null, null);
        }

        $at = StreamCursor::of(DirectMessage::query()->where('id', '>=', $edge)->orderBy('id')->firstOrFail(['id', 'created_at']))->at;

        return new SearchPage($rows, new StreamCursor($at, $edge), $at);
    }

    /** @return Builder<DirectMessage> as far as the index goes, which is what a window counts */
    private function sent(Member $viewer): Builder
    {
        return DirectMessage::query()->forceIndex(self::SENT_INDEX)
            ->where('sender_id', $viewer->getKey())
            ->where('is_draft', false)
            ->whereNull('sender_deleted_at');
    }

    /** @return Builder<DirectMessageRecipient> as far as the index goes, which is what a window counts */
    private function receipts(Member $viewer): Builder
    {
        return DirectMessageRecipient::query()
            ->where('recipient_id', $viewer->getKey())
            ->whereNull('recipient_deleted_at');
    }

    /**
     * The message one side's window ends at, or null when the side holds no more than the window.
     *
     * @param  Builder<DirectMessage>|Builder<DirectMessageRecipient>  $side
     */
    private function edge(Builder $side, string $key, ?int $beforeId, int $window): ?int
    {
        $last = $side->when($beforeId !== null, fn (Builder $q) => $q->where($key, '<', $beforeId))
            ->orderByDesc($key)
            ->offset($window - 1)
            ->limit(2)
            ->pluck($key);

        return $last->count() === 2 ? (int) $last->first() : null;
    }

    /**
     * @param  Builder<DirectMessage>  $query
     * @param  non-empty-list<string>  $terms
     * @return Builder<DirectMessage>
     */
    private function matching(Builder $query, array $terms): Builder
    {
        foreach ($terms as $term) {
            $query->where(fn (Builder $q) => SearchCollation::orWhereContains(SearchCollation::whereContains($q, 'body', $term), 'subject', $term));
        }

        return $query;
    }

    /**
     * A sent message carries one recipient, whose conversation it opens in: an upgraded one may have
     * gone to a whole community.
     *
     * @param  list<int>  $ids
     * @return Collection<int, DirectMessage>
     */
    private function rows(Member $viewer, array $ids): Collection
    {
        return DirectMessage::query()
            ->with([
                'sender.avatar.file',
                'recipients' => fn ($receipts) => $receipts
                    ->whereNotNull('recipient_id')
                    ->where('recipient_id', '!=', $viewer->getKey())
                    ->orderBy('id')
                    ->limit(1),
                'recipients.recipient.avatar.file',
            ])
            ->whereKey($ids)
            ->orderByDesc('id')
            ->get();
    }
}
