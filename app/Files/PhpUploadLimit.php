<?php

declare(strict_types=1);

namespace App\Files;

use App\SiteCheck\BeforeInstallCheck;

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
        // PHP reads 0 as no limit.
        $bytes = BeforeInstallCheck::bytes($this->value ?? (string) ini_get('upload_max_filesize'));

        return $bytes !== null && $bytes > 0 ? $bytes : null;
    }

    /** The smaller of an app cap and PHP's, for what a member is told and what the browser aims at. */
    public static function within(int $bytes): int
    {
        $php = app(self::class)->bytes();

        return $php === null ? $bytes : min($bytes, $php);
    }
}
