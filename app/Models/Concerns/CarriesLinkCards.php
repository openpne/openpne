<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\LinkCard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A long body, where each line that is only a URL has a card (docs/internals/link-cards.md, "Several cards in a long body"). */
interface CarriesLinkCards
{
    /** @return BelongsToMany<LinkCard, covariant Model> */
    public function linkCards(): BelongsToMany;
}
