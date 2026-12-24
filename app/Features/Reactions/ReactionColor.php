<?php

declare(strict_types=1);

namespace App\Features\Reactions;

/** The grounds a word may stand on: a closed set, each dark enough for white text at 4.5:1 in either color mode. */
enum ReactionColor: string
{
    case Red = 'red';
    case Orange = 'orange';
    case Green = 'green';
    case Blue = 'blue';
    case Purple = 'purple';
    case Pink = 'pink';
    case Gray = 'gray';

    public function hex(): string
    {
        return match ($this) {
            self::Red => '#c62828',
            self::Orange => '#b45309',
            self::Green => '#15803d',
            self::Blue => '#1d4ed8',
            self::Purple => '#7e22ce',
            self::Pink => '#be185d',
            self::Gray => '#57534e',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Red => __('Red'),
            self::Orange => __('Orange'),
            self::Green => __('Green'),
            self::Blue => __('Blue'),
            self::Purple => __('Purple'),
            self::Pink => __('Pink'),
            self::Gray => __('Gray'),
        };
    }
}
