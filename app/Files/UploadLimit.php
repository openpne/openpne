<?php

declare(strict_types=1);

namespace App\Files;

/**
 * The per-file cap on every image upload; PHP's own ini limits are not folded
 * in, so a cap above `upload_max_filesize` refuses as a failed upload rather than as a size
 * (docs/internals/images.md, "Upload size"). A blank or non-positive setting is the shipped default,
 * not a cap of zero that would refuse every upload on the site.
 */
final class UploadLimit
{
    public const DEFAULT_KILOBYTES = 5120;

    public const DEFAULT_DIMENSION = 5000;

    /** Per-side pixel limit on an upload, and the side a stored image may declare; blank is the default. */
    public static function dimension(): int
    {
        $configured = (int) config('openpne.images.max_upload_dimension');

        return $configured > 0 ? $configured : self::DEFAULT_DIMENSION;
    }

    public static function kilobytes(): int
    {
        $configured = (int) config('openpne.images.max_upload_kilobytes');

        return $configured > 0 ? $configured : self::DEFAULT_KILOBYTES;
    }

    public static function bytes(): int
    {
        return self::kilobytes() * 1024;
    }

    /** The cap as a member meets it: the setting, or PHP's own limit where that is smaller. */
    public static function statedBytes(): int
    {
        return PhpUploadLimit::within(self::bytes());
    }

    /** The stated cap as shown to a member: whole megabytes when it is one, else kilobytes, so the stated size is never above the enforced one. */
    public static function label(): string
    {
        return self::labelForBytes(self::statedBytes());
    }

    public static function labelForBytes(int $bytes): string
    {
        return $bytes < 1024 ? $bytes.' B' : self::labelFor(intdiv($bytes, 1024));
    }

    public static function labelFor(int $kilobytes): string
    {
        return $kilobytes % 1024 === 0 ? intdiv($kilobytes, 1024).' MB' : $kilobytes.' KB';
    }
}
