<?php

declare(strict_types=1);

namespace App\Features\Import;

use Illuminate\Support\Str;

/** The form in which the ids of another service are kept: a hash, whatever they are made of there. */
final class Origin
{
    public static function group(string $source, string $id): string
    {
        return self::hash(self::source($source), $id);
    }

    public static function author(string $source, string $id): string
    {
        return self::hash(self::source($source), $id);
    }

    /** Within its imported group, so without the service. */
    public static function post(PostKind $kind, string $id): string
    {
        return self::hash($kind->value, $id);
    }

    /** Two files that write the service "LINE" and "line " speak of one. */
    private static function source(string $name): string
    {
        return mb_strtolower(Str::trim($name));
    }

    private static function hash(string $of, string $id): string
    {
        return hash('sha256', $of."\n".$id);
    }
}
