<?php

declare(strict_types=1);

namespace App\Files;

/**
 * PHP's `upload_max_filesize` as the web request sees it, or null on the command line, whose ini is
 * not the one that receives uploads (docs/internals/images.md, "Upload size").
 */
final class PhpUploadLimit
{
    public function __construct(
        private readonly string $sapi = PHP_SAPI,
        private readonly ?string $value = null,
    ) {}

    public function bytes(): ?int
    {
        if ($this->sapi === 'cli') {
            return null;
        }
        // PHP's own parser, whose warning on a malformed value is silenced, gives the size PHP enforces; 0 or below is no limit.
        $bytes = @ini_parse_quantity($this->value ?? (string) ini_get('upload_max_filesize'));

        return $bytes > 0 ? $bytes : null;
    }

    /** The smaller of an app cap and PHP's, for what a member is told and what the browser aims at. */
    public static function within(int $bytes): int
    {
        $php = app(self::class)->bytes();

        return $php === null ? $bytes : min($bytes, $php);
    }
}
