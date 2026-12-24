<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Models\LinkCard;

/** A card as one body holds it: the card is shared by every body with its URL, and `hidden` is this body's author's choice. */
final readonly class AttachedCard
{
    public function __construct(public LinkCard $card, public bool $hidden) {}
}
