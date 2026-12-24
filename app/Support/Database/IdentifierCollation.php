<?php

namespace App\Support\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * See docs/internals/text-comparison.md, "Identifiers".
 */
final class IdentifierCollation
{
    public const MYSQL = 'utf8mb4_0900_as_ci';

    public const MARIADB = 'utf8mb4_uca1400_nopad_as_ci';

    public const SQLITE = 'NOCASE';

    /** Beyond this no text is an address someone typed, though one padded with ignored characters still matches. */
    private const KEYED_BYTES = 2048;

    /** Null on an engine OpenPNE 4 does not support, whose columns keep the table's own collation. */
    public static function for(Connection $connection): ?string
    {
        return match ($connection->getDriverName()) {
            'mysql' => self::MYSQL,
            'mariadb' => self::MARIADB,
            'sqlite' => self::SQLITE,
            default => null,
        };
    }

    /**
     * One key for every text these columns take for the same value, whether or not a row holds it, and
     * one for all texts too long to weigh. $value is lowercased, as sign-in looks it up.
     */
    public static function key(Connection $connection, string $value): string
    {
        $collation = self::for($connection);
        $value = strlen($value) > self::KEYED_BYTES ? '' : $value;

        // Lowercased text that NOCASE matches is the same text.
        if ($collation === null || $collation === self::SQLITE) {
            return hash('sha256', $value);
        }

        return hash('sha256', (string) $connection->scalar(
            "select hex(weight_string(cast(? as char character set utf8mb4) collate {$collation}))",
            [$value],
        ));
    }

    /** Everything that writes or looks up these columns trims with Str::trim, so a stored value this is true of cannot be matched. */
    public static function hasEdgeWhitespace(string $value): bool
    {
        return Str::trim($value) !== $value;
    }
}
