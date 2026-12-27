<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Http\Middleware\KeepPageForDevice;
use App\Jobs\FetchLinkCard;
use App\Jobs\SyncLinkCard;
use App\Support\LinkCardStatus;
use App\Support\ReadOnlySite;
use Illuminate\Database\Eloquent\Model;

/**
 * Starts link-card work from a page view, which is what reaches records no write examined and
 * cards that have since expired. Called from controllers after authorization (never a
 * serializer) for a detail page and the lists it renders, talk included ({@see ensureAll()}), but never
 * a feed, which would queue a page's worth of jobs.
 */
final class LinkCardSync
{
    public function __construct(private readonly LinkCardSettings $settings) {}

    /**
     * A listing's read trigger, bounded because a record is examined once, a refresh is gated
     * by `LinkCard::isDueForFetch` (a row of ours by its one conversion), and a URL is one card. Pass
     * only the records the page renders: a reply's parent arrives without its card loaded, so
     * examining it would mark a body nobody looked at.
     *
     * @param  iterable<Model>  $records
     */
    public function ensureAll(iterable $records): void
    {
        foreach ($records as $record) {
            $this->ensure($record);
        }
    }

    /**
     * The two cases are not the same job: a record nobody has parsed needs its body read, while one
     * whose card has expired knows its URL. Going through `SyncLinkCard` for the latter would
     * re-parse the body and re-queue a job per view while the card sits in its backoff; the claim
     * would stop the fetch but not the queue churn.
     */
    public function ensure(?Model $record): void
    {
        if ($record === null || KeepPageForDevice::asked() || ReadOnlySite::declared()) {
            return;
        }

        ReadOnlySite::skip(fn () => $this->start($record));
    }

    private function start(Model $record): void
    {
        // Queued whatever the setting says: the job examines a body once in its life either way, and
        // only a fetch is the setting's to withhold.
        if ($record->getAttribute('link_card_synced_at') === null) {
            SyncLinkCard::dispatch($record::class, (int) $record->getKey());

            return;
        }

        foreach ($record->attachedCards() as $attached) {
            $this->refresh($attached);
        }
    }

    private function refresh(AttachedCard $attached): void
    {
        $card = $attached->card;

        // A row of ours still carrying a fetch needs no fetch to be repaired, so neither the setting
        // nor due-ness holds it back (docs/internals/link-cards.md, "Rows written before this existed").
        if ($card->status !== LinkCardStatus::Internal && InternalUrl::of($card->url)->isSelfHosted) {
            FetchLinkCard::dispatch($card->id);

            return;
        }

        if (! $this->settings->enabled() || $attached->hidden) {
            return;
        }

        // The same predicate the queueing side and the claim use — see LinkCard::isDueForFetch.
        if ($card->isDueForFetch()) {
            FetchLinkCard::dispatch($card->id);
        }
    }
}
