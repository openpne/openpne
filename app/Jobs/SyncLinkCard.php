<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Features\GroupTalk\TalkCardDelivery;
use App\LinkCard\BodyParts;
use App\LinkCard\InternalCardRow;
use App\LinkCard\InternalUrl;
use App\LinkCard\LinkCardSettings;
use App\LinkCard\LinkUrl;
use App\Models\Concerns\CarriesLinkCards;
use App\Models\GroupMessage;
use App\Models\LinkCard;
use App\Support\BodyFormat;
use App\Support\BodyRenderer;
use App\Support\LinkCardStatus;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keyed by the record where FetchLinkCard is keyed by the URL, and a body's first URL becomes
 * a card, and in a long body each line that is only a URL (docs/internals/link-cards.md, "When a card is fetched"
 * and "Several cards in a long body").
 */
class SyncLinkCard implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** The rest of a longer body's URLs stay links, and nothing is asked of their sites. */
    public const MOST_CARDS = 10;

    /** Long enough to swallow the duplicates an edit-in-quick-succession produces. */
    public int $uniqueFor = 300;

    /**
     * @param  class-string<Model>  $model
     */
    public function __construct(public readonly string $model, public readonly int $id) {}

    /**
     * afterCommit is the point: the job re-reads the record by id, and the writes it follows happen
     * inside a transaction a worker could otherwise read before or during.
     *
     * A link to this site needs no fetch, so the answer to the write has its card or poll already
     * (docs/internals/link-cards.md, "When a card is fetched").
     */
    public static function for(Model $record): void
    {
        if (! InternalUrl::isMentionedIn((string) $record->getAttribute('body'))) {
            self::dispatch($record::class, (int) $record->getKey())->afterCommit();

            return;
        }

        DB::afterCommit(static function () use ($record): void {
            try {
                (new self($record::class, (int) $record->getKey()))->handle(app(LinkCardSettings::class));
                self::reread($record);
            } catch (Throwable $e) {
                // The record is written, so its author is not to be told that it failed, not even where the queue
                // fails as well: the next view of the record looks for its links again.
                report($e);
                rescue(static function () use ($record): void {
                    self::dispatch($record::class, (int) $record->getKey());
                });
            }
        });
    }

    /** Gives $record the card just attached, unless its body has changed since. */
    private static function reread(Model $record): void
    {
        $columns = ['link_card_id', 'hidden_link_card_id', 'link_card_synced_at'];
        $now = $record->newQuery()->whereKey($record->getKey())->where('body', $record->getAttribute('body'))->first($columns);
        if ($now === null) {
            return;
        }

        foreach ($columns as $column) {
            $record->setAttribute($column, $now->getAttribute($column));
        }
        $record->syncOriginalAttributes($columns);
        $record->unsetRelation('linkCard')->unsetRelation('linkCards');
    }

    public function uniqueId(): string
    {
        return $this->model.':'.$this->id;
    }

    public function handle(LinkCardSettings $settings): void
    {
        $record = $this->model::query()->find($this->id);

        if ($record === null) {
            return;
        }

        $body = (string) $record->getAttribute('body');
        $format = $record->getAttribute('format') ?? BodyFormat::Plain;

        $url = $this->firstFetchableUrl($body, $format);

        if ($record instanceof CarriesLinkCards) {
            $this->syncLong($record, $body, $format, $url, $settings);

            return;
        }

        $link = $url === null ? null : InternalUrl::of($url);

        if ($link !== null && $link->isSelfHosted) {
            $card = $this->internalCardFor($url, $link);

            if ($this->attach($record, $body, $format, $card?->id) && $card?->internal_context !== null) {
                $this->deliver($record);
            }

            return;
        }

        if ($url === null) {
            // Marked as looked at, so the read path stops asking about a body that has no card.
            $this->attach($record, $body, $format, null);

            return;
        }

        $card = $this->cardFor($url);

        if (! $this->attach($record, $body, $format, $card->id)) {
            // The body changed under us; the card belongs to text that is no longer there.
            return;
        }

        // Read last: the switch governs fetching alone, so the body is examined and holds its pending
        // card either way, and the read trigger fetches it once the switch returns.
        // A card its author took off is not fetched on this body's behalf.
        if ($card->isDueForFetch() && $settings->enabled() && (int) $record->getAttribute('hidden_link_card_id') !== $card->id) {
            FetchLinkCard::dispatch($card->id);
        }

        // Read again after the attach: a fetch that finished in between looked for this record too early to find it.
        if ($settings->enabled() && $card->fresh()?->isRenderable()) {
            $this->deliver($record);
        }
    }

    private function syncLong(Model&CarriesLinkCards $record, string $body, BodyFormat $format, ?string $firstUrl, LinkCardSettings $settings): void
    {
        $first = $firstUrl === null ? null : $this->rowOf($firstUrl);
        $cards = [];
        foreach (BodyParts::urls($body, $format) as $url) {
            $card = $url === $firstUrl ? $first : $this->rowOf($url);
            if ($card !== null) {
                $cards[$card->id] = $card;
            }
            if (count($cards) === self::MOST_CARDS) {
                break;
            }
        }

        if (! $this->attachLong($record, $body, $format, $first?->id, array_keys($cards)) || ! $settings->enabled()) {
            return;
        }

        foreach ($record->fresh()?->attachedCards() ?? [] as $attached) {
            if (! $attached->hidden && $attached->card->isDueForFetch()) {
                FetchLinkCard::dispatch($attached->card->id);
            }
        }
    }

    /** The row for $url, whether or not it is an address of ours. */
    private function rowOf(string $url): ?LinkCard
    {
        $link = InternalUrl::of($url);

        return $link->isSelfHosted ? $this->internalCardFor($url, $link) : $this->cardFor($url);
    }

    /** Talk alone keeps a list open that a card has to reach later. */
    private function deliver(Model $record): void
    {
        if ($record instanceof GroupMessage) {
            TalkCardDelivery::attached($record);
        }
    }

    /**
     * Conditional on the body still being the one this job read: an unconditional write would put
     * the old body's card under new text, and the edit's own job can be dropped while ShouldBeUnique
     * holds the lock. It updates through the query builder so a sync never bumps updated_at.
     */
    private function attach(Model $record, string $body, BodyFormat $format, ?int $cardId): bool
    {
        return $this->asRead($record, $body, $format)->toBase()->update([
            'link_card_id' => $cardId,
            'link_card_synced_at' => CarbonImmutable::now(),
        ]) === 1;
    }

    /**
     * As attach(), with the cards of the body's lines. What the author took off stays off while the link is anywhere in
     * the body: such a card keeps its row though no line is its own.
     *
     * @param  list<int>  $cardIds
     */
    private function attachLong(Model&CarriesLinkCards $record, string $body, BodyFormat $format, ?int $firstId, array $cardIds): bool
    {
        return DB::transaction(function () use ($record, $body, $format, $firstId, $cardIds): bool {
            $now = $this->asRead($record, $body, $format)->lockForUpdate()->first();
            if ($now === null) {
                return false;
            }

            $held = $record->linkCards()->get();
            $hidden = $held->filter(static fn (LinkCard $card): bool => (bool) $card->pivot->is_hidden);
            $hiddenFirst = LinkCard::find($now->getAttribute('hidden_link_card_id'));
            if ($hiddenFirst !== null) {
                $hidden->push($hiddenFirst);
            }
            $linked = array_flip(array_filter(array_map(static fn (string $url): ?string => BodyParts::normalized($url, $format), BodyRenderer::urls($body, $format))));
            $hiddenIds = $hidden->filter(static fn (LinkCard $card): bool => isset($linked[$card->url]))->modelKeys();

            $record->linkCards()->sync(array_map(
                static fn (bool $isHidden): array => ['is_hidden' => $isHidden],
                array_fill_keys($hiddenIds, true) + array_fill_keys($cardIds, false),
            ));

            // One taken off and no longer linked here is remembered in the column, as in a short body.
            $hiddenId = in_array($firstId, $hiddenIds, true) ? $firstId : ($hiddenFirst !== null && ! in_array($hiddenFirst->id, $hiddenIds, true) ? $hiddenFirst->id : null);
            $record->newQuery()->whereKey($record->getKey())->toBase()
                ->update(['link_card_id' => $firstId, 'hidden_link_card_id' => $hiddenId, 'link_card_synced_at' => CarbonImmutable::now()]);

            return true;
        }, attempts: 3);
    }

    /** @return Builder<Model> the record while its body is still the one this job read */
    private function asRead(Model $record, string $body, BodyFormat $format): Builder
    {
        $query = $record->newQuery()->whereKey($record->getKey())->where('body', $body);

        // timeline_posts has no format column; there is nothing to pin for it.
        return $record->getAttribute('format') === null ? $query : $query->where('format', $format->value);
    }

    /**
     * The first URL in the body that this app would actually fetch.
     *
     * Normalisation is the filter as well as the key: it rejects the schemes, ports and credential
     * forms the fetcher would refuse anyway, so a body whose only link is `mailto:` yields no card
     * rather than a card that can never be filled in.
     */
    private function firstFetchableUrl(string $body, BodyFormat $format): ?string
    {
        foreach (BodyRenderer::urls($body, $format) as $url) {
            $normalized = BodyParts::normalized($url, $format);

            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    /** The row for $url, awaiting its fetch. */
    private function cardFor(string $url): LinkCard
    {
        return $this->rowFor($url, ['status' => LinkCardStatus::Pending]);
    }

    /**
     * No row is minted for an address of ours that names nothing a card can be built from, while a
     * row already there is converted either way
     * (docs/internals/link-cards.md, "Rows written before this existed").
     */
    private function internalCardFor(string $url, InternalUrl $link): ?LinkCard
    {
        $card = $link->target === null
            ? LinkCard::where('url_hash', LinkUrl::hash($url))->first()
            : $this->rowFor($url, InternalCardRow::attributes($link));

        if ($card === null) {
            return null;
        }

        InternalCardRow::convert($card, $link);

        return $card;
    }

    /**
     * The row for $url, created with $attributes if this is the first time anyone has posted it.
     *
     * firstOrCreate races against another worker doing the same, and the unique index is what
     * settles it; the loser reads back the winner's row rather than failing the job.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function rowFor(string $url, array $attributes): LinkCard
    {
        $hash = LinkUrl::hash($url);

        try {
            return LinkCard::firstOrCreate(['url_hash' => $hash], ['url' => $url] + $attributes);
        } catch (UniqueConstraintViolationException) {
            return LinkCard::where('url_hash', $hash)->firstOrFail();
        }
    }
}
