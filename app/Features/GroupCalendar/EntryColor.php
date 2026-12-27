<?php

declare(strict_types=1);

namespace App\Features\GroupCalendar;

/** A color picked for an entry; what each looks like is in resources/js/components/sections/identity-visual.ts. */
enum EntryColor: string
{
    case Red = 'red';
    case Orange = 'orange';
    case Amber = 'amber';
    case Green = 'green';
    case Teal = 'teal';
    case Blue = 'blue';
    case Violet = 'violet';
    case Pink = 'pink';
}
