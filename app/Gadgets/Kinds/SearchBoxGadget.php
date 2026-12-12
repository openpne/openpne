<?php

declare(strict_types=1);

namespace App\Gadgets\Kinds;

use App\Gadgets\GadgetKind;

/** A member or group search form (OpenPNE 3 default/searchBox). */
class SearchBoxGadget extends GadgetKind
{
    public function name(): string
    {
        return 'searchBox';
    }

    public function label(): string
    {
        return __('Search Box');
    }

    public function description(): string
    {
        return __('A search box for members or %communities%.');
    }

    public function contexts(): array
    {
        return ['home'];
    }

    public function component(): string
    {
        return 'gadget.search-box';
    }

    public function partId(int $gadgetId): ?string
    {
        return 'searchLine_'.$gadgetId;
    }
}
