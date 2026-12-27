<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\LinkCard;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Fulfils CarriesLinkCards. */
trait HasLinkCards
{
    use HasLinkCard;

    /** @return BelongsToMany<LinkCard, $this> */
    public function linkCards(): BelongsToMany
    {
        return $this->belongsToMany(LinkCard::class, 'body_link_cards')->withPivot('is_hidden');
    }
}
