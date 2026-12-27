<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\LinkCard\AttachedCard;
use App\Models\LinkCard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

trait HasLinkCard
{
    public function linkCard(): BelongsTo
    {
        return $this->belongsTo(LinkCard::class);
    }

    /**
     * Must run inside the same transaction as the body write. Clearing `link_card_synced_at` too is
     * what offers the record to the read path again: with `link_card_id` null, a non-null value there
     * means "examined, no URL".
     */
    public function clearLinkCard(): void
    {
        $this->link_card_id = null;
        $this->link_card_synced_at = null;
        // An already-loaded relation would go on serving the old card from this same instance.
        $this->unsetRelation('linkCard');
    }

    /**
     * Call it after filling the model and before saving it, so Eloquent's own dirty tracking answers
     * the question. Only `body` and `format` count: an edit to a title, a visibility or a venue
     * leaves the URL where it was, and clearing there would re-fetch the same page for nothing.
     */
    public function clearLinkCardIfBodyChanged(): void
    {
        if ($this->isDirty(['body', 'format'])) {
            $this->clearLinkCard();
        }
    }

    /** The author took this card off the body. An edit that keeps the first link brings the same card back to it, hidden still. */
    public function hidesLinkCard(): bool
    {
        return $this->link_card_id !== null && (int) $this->hidden_link_card_id === (int) $this->link_card_id;
    }

    /**
     * Every card this body holds, by its URL: that of its first link and, in a long body, those of its lines. A line's
     * card stays through an edit, so until the job has read the new body one of these may be of a line that is gone.
     *
     * @return array<string, AttachedCard>
     */
    public function attachedCards(): array
    {
        $cards = [];
        if ($this instanceof CarriesLinkCards) {
            foreach ($this->loadMissing('linkCards')->getRelation('linkCards') as $card) {
                $cards[$card->url] = new AttachedCard($card, (bool) $card->pivot->is_hidden);
            }
        }

        $first = $this->link_card_id === null ? null : $this->loadMissing('linkCard')->getRelation('linkCard');
        if ($first instanceof LinkCard) {
            $cards[$first->url] = new AttachedCard($first, $this->hidesLinkCard());
        }

        return $cards;
    }

    public function hasSyncedLinkCard(): bool
    {
        return $this->link_card_synced_at !== null;
    }

    /**
     * @return array{link_card_id: int|null, link_card_synced_at: CarbonImmutable}
     */
    public static function linkCardAttributes(?int $cardId): array
    {
        return ['link_card_id' => $cardId, 'link_card_synced_at' => CarbonImmutable::now()];
    }
}
