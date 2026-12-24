<?php

declare(strict_types=1);

namespace App\Features\Stickers;

/**
 * How a word sticker is drawn. The value is stored with the message and names the drawing in
 * resources/js/components/stickers/sticker.tsx, so a case is never renamed.
 */
enum StickerLook: string
{
    case Pop = 'pop';

    case Shout = 'shout';

    case Balloon = 'balloon';

    case Seal = 'seal';

    case Brush = 'brush';

    case Party = 'party';

    case Gloom = 'gloom';

    case Neon = 'neon';

    public function label(): string
    {
        return match ($this) {
            self::Pop => __('Pop'),
            self::Shout => __('Shout'),
            self::Balloon => __('Speech balloon'),
            self::Seal => __('Seal'),
            self::Brush => __('Calligraphy'),
            self::Party => __('Celebration'),
            self::Gloom => __('Gloomy'),
            self::Neon => __('Neon'),
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
