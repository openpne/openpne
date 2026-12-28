<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Features\GroupTalk\TalkCardDelivery;
use App\Files\ImageProcessorUnavailableException;
use App\LinkCard\InternalCardRow;
use App\LinkCard\InternalUrl;
use App\LinkCard\LinkCardImage;
use App\LinkCard\LinkCardSettings;
use App\LinkCard\MetadataExtractor;
use App\LinkCard\OembedClient;
use App\Models\File;
use App\Models\LinkCard;
use App\Outbound\OutboundException;
use App\Outbound\OutboundLimit;
use App\Outbound\SafeHttpFetcher;
use App\Outbound\WaitAllowance;
use App\Support\LinkCardStatus;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The only job that talks to the network. How duplicates are collapsed, how the fetch is claimed
 * and how a write back is fenced are in docs/internals/link-cards.md, "Two workers, one URL".
 */
class FetchLinkCard implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** A retry is a stored backoff on the row, not a queue retry. */
    public int $tries = 1;

    /** Longer than the job's own budget as shipped, so the lease outlives the work it guards. */
    private const LEASE_SECONDS = 120;

    /** Only after a burst has settled is a second attempt at the same URL worth queueing. */
    public int $uniqueFor = 300;

    /** How often the job was put off, and when it stops: a page of the entry itself asks again. */
    public int $postponed = 0;

    private const MAX_POSTPONED = 20;

    public function __construct(public readonly int $linkCardId) {}

    public function uniqueId(): string
    {
        return (string) $this->linkCardId;
    }

    public function handle(
        SafeHttpFetcher $fetcher,
        MetadataExtractor $extractor,
        OembedClient $oembed,
        LinkCardImage $images,
        LinkCardSettings $settings,
    ): void {
        $card = LinkCard::find($this->linkCardId);

        if ($card === null) {
            return;
        }

        // Decided from the URL, before the setting, the lease and the row's own status, so this app
        // never requests its own pages whatever state a row is in and converts one whatever the setting says.
        $link = InternalUrl::of($card->url);

        if ($link->isSelfHosted) {
            InternalCardRow::convert($card, $link);

            return;
        }

        // Re-checked here, not only where the job was queued: the setting can be turned off while
        // work is already on the queue, and that must stop the outbound request rather than merely
        // hide its result.
        if (! $settings->enabled()) {
            return;
        }

        $isCounted = WaitAllowance::holdsUpMails();
        foreach ($isCounted ? [WaitAllowance::linkCardsOf($card->url), WaitAllowance::linkCards()] : [] as $allowance) {
            if ($allowance->isSpent()) {
                $this->postpone($card, $allowance->secondsUntilRenewed());

                return;
            }
        }

        // The claim's own `status != internal` condition answers the row this check cannot: one
        // already marked internal whose URL has stopped reading as ours after a host was renamed.
        $lease = $card->claimFetch(self::LEASE_SECONDS);

        if ($lease === null) {
            return; // Another worker holds it.
        }

        $begun = microtime(true);
        $deadline = $begun + OutboundLimit::of('job_timeout', 20);
        $imported = null;

        try {
            $attributes = $this->fetched($card, $fetcher, $extractor, $oembed, $images, $deadline, $imported);
        } catch (OutboundException $e) {
            if ($e->isResting()) {
                $this->postpone($card, $e->retryAfter, $lease);

                return;
            }
            $attributes = $this->failed($card);
        } finally {
            if ($isCounted) {
                WaitAllowance::linkCards()->spend(microtime(true) - $begun);
            }
        }

        $previous = $card->image_file_id;
        $drawn = $card->isRenderable();

        if (! $card->completeFetch($lease, $attributes)) {
            // The lease moved on while this was fetching, so the row keeps what the newer worker
            // wrote and the image downloaded here is referenced by nothing.
            $imported?->delete();

            return;
        }

        // A success re-points the row (to the new picture or to none), so the one it held is referenced by nothing.
        if ($previous !== null && array_key_exists('image_file_id', $attributes) && $attributes['image_file_id'] !== $previous) {
            LinkCardImage::deleteGeneration($previous, $card->id);
        }

        // A refresh of a card already drawn is left for the next page load.
        if (! $drawn && ($attributes['status'] ?? null) === LinkCardStatus::Ok) {
            TalkCardDelivery::filled($card);
        }
    }

    /** A new job rather than a release, which would count as a try. SQS delays a job by 15 minutes at most. */
    private function postpone(LinkCard $card, int $untilRenewed, ?CarbonImmutable $lease = null): void
    {
        if ($this->postponed >= self::MAX_POSTPONED) {
            return;
        }

        // Spread out, so that they do not come back all at once.
        $wait = $untilRenewed + random_int(1, min(600, 60 * ($this->postponed + 1)));

        // The row waits as long as the job, or every page that shows the card would queue one more.
        $waits = $lease === null
            ? $card->claimFetch($wait) !== null
            : $card->completeFetch($lease, ['next_attempt_at' => CarbonImmutable::now()->addSeconds($wait)]);
        if (! $waits) {
            return;
        }

        $later = new self($this->linkCardId);
        $later->postponed = $this->postponed + 1;
        // Past the unique lock, which this job still holds.
        app(Dispatcher::class)->dispatch($later->delay($wait));
    }

    /**
     * The attributes describing a successful fetch.
     *
     * @param  File|null  $imported  Set to the stored image, so the caller can remove it if the
     *                               result turns out to be unwritable.
     * @return array<string, mixed>
     *
     * @throws OutboundException
     */
    private function fetched(
        LinkCard $card,
        SafeHttpFetcher $fetcher,
        MetadataExtractor $extractor,
        OembedClient $oembed,
        LinkCardImage $images,
        float $deadline,
        ?File &$imported,
    ): array {
        $response = $fetcher->get($card->url, OutboundLimit::of('max_html_bytes', 512 * 1024), $deadline);

        if ($response->status !== 200 || ! str_contains($response->mediaType(), 'html')) {
            return $this->failed($card);
        }

        $metadata = $extractor->extract($response->body, $response->charset(), $response->url);

        $pictureLater = false;

        // The second request is only worth making when the page left something out; a page that
        // described itself fully has already answered.
        if ($metadata->oembedUrl !== null && (! $metadata->isUsable() || $metadata->imageUrl === null)) {
            try {
                $metadata = $metadata->completedWith($oembed->fetch($metadata->oembedUrl, $deadline));
            } catch (OutboundException $e) {
                // With nothing to show yet the whole card is put off.
                if (! $metadata->isUsable()) {
                    throw $e;
                }
                $pictureLater = true;
            }
        }

        if (! $metadata->isUsable()) {
            // Reached and read but with nothing to show: recorded as a failure like any other, so
            // the same backoff decides when it is asked again.
            return $this->failed($card);
        }

        try {
            $image = $metadata->imageUrl === null ? null : $images->import($metadata->imageUrl, $card->id, $deadline);
        } catch (ImageProcessorUnavailableException|OutboundException) {
            // The text renders now and the picture is asked for again after the backoff; bytes the
            // sidecar cannot load are an outage too, so a broken og:image cannot fail the job at will.
            // So does a picture whose host has used up its time.
            $image = null;
            $pictureLater = true;
        }
        $imported = $image['file'] ?? null;

        $text = [
            'status' => LinkCardStatus::Ok,
            'title' => $metadata->title,
            'description' => $metadata->description,
            'site_name' => $metadata->siteName,
            'author_name' => $metadata->authorName,
            'fetched_at' => CarbonImmutable::now(),
        ];

        if ($pictureLater) {
            // The picture the card already has stays with it, as a failure leaves it.
            return $text + $this->staleUntil($card);
        }

        return $text + [
            'image_file_id' => $image['file']->id ?? null,
            'image_width' => $image['width'] ?? null,
            'image_height' => $image['height'] ?? null,
            'failure_count' => 0,
            'expires_at' => CarbonImmutable::now()->addDays(7),
            // Released, so a refresh after expiry can claim it.
            'next_attempt_at' => null,
        ];
    }

    /**
     * Stale at once, so the card is due again the moment its backoff elapses.
     *
     * @return array<string, mixed>
     */
    private function staleUntil(LinkCard $card): array
    {
        $failures = $card->failure_count + 1;

        return [
            'failure_count' => min($failures, 255),
            'expires_at' => CarbonImmutable::now(),
            'next_attempt_at' => LinkCard::backoffAfter($failures),
        ];
    }

    /**
     * A card that already renders is not demoted by a failure; only the schedule moves
     * (docs/internals/link-cards.md, "Two workers, one URL").
     *
     * @return array<string, mixed>
     */
    private function failed(LinkCard $card): array
    {
        $failures = $card->failure_count + 1;

        $schedule = [
            'failure_count' => min($failures, 255),
            'fetched_at' => CarbonImmutable::now(),
            'next_attempt_at' => LinkCard::backoffAfter($failures),
        ];

        if ($card->isRenderable()) {
            // expires_at stays in the past, so once the backoff elapses this is due again.
            return $schedule;
        }

        return $schedule + ['status' => LinkCardStatus::Failed, 'expires_at' => null];
    }
}
