<?php

declare(strict_types=1);

namespace App\Features\Reactions;

/** What the member who presses a reaction sees, and nobody else (resources/js/lib/reactions/effects.ts). */
enum ReactionEffect: string
{
    case None = 'none';
    case Bounce = 'bounce';
    case Confetti = 'confetti';
    case Rise = 'rise';

    public function label(): string
    {
        return match ($this) {
            self::None => __('No effect'),
            self::Bounce => __('Bounce'),
            self::Confetti => __('Confetti'),
            self::Rise => __('Many float up'),
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(static fn (self $effect): array => [$effect->value, $effect->label()], self::cases()), 1, 0);
    }
}
