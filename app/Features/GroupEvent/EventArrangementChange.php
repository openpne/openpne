<?php

declare(strict_types=1);

namespace App\Features\GroupEvent;

/** Stored as the `reason` of the feed row, so a value once written stays readable. */
enum EventArrangementChange: string
{
    case Date = 'date';
    case Place = 'place';
    case DateAndPlace = 'date_and_place';
}
