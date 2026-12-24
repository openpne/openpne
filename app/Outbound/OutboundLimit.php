<?php

declare(strict_types=1);

namespace App\Outbound;

final class OutboundLimit
{
    /**
     * A time or size limit of openpne.outbound. A value below 1 falls back to $fallback: zero would lift a timeout, spend a
     * deadline before the first request or read no byte at all. The default rather than a bare 1, so a mistyped value behaves
     * like an unset one.
     */
    public static function of(string $key, int $fallback): int
    {
        $value = (int) config("openpne.outbound.{$key}");

        return $value > 0 ? $value : $fallback;
    }
}
