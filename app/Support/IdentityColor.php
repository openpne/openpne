<?php

declare(strict_types=1);

namespace App\Support;

/** A color picked for a group or a calendar entry; what each looks like is in resources/js/components/sections/identity-visual.ts. */
enum IdentityColor: string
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
