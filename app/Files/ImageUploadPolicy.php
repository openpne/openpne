<?php

declare(strict_types=1);

namespace App\Files;

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;

/** The server's rules stay the gate; a picker that skipped this sends what it picked. */
final class ImageUploadPolicy
{
    /** @return array{accept: string, shrink: array{maxEdge: int, passthroughBytes: int, maxBytes: int, quality: float, keepsFrames: bool}|null, crop: array{maxBytes: int, quality: float}, attachmentMaxBytes: int} */
    public static function shared(): array
    {
        return [
            'accept' => image_upload_accept(),
            'shrink' => self::shrink(),
            // Outside `shrink`, whose null tells the attachment pickers the site switched shrinking off.
            'crop' => ['maxBytes' => UploadLimit::statedBytes(), 'quality' => self::quality()],
            'attachmentMaxBytes' => AttachmentLimit::statedBytes(),
        ];
    }

    /**
     * Neither threshold exceeds the upload rules' own, so a picture that would be refused unshrunk
     * is shrunk; `quality` is the canvas's 0..1, the config's 0..100 divided here.
     *
     * @return array{maxEdge: int, passthroughBytes: int, maxBytes: int, quality: float, keepsFrames: bool}|null
     */
    public static function shrink(): ?array
    {
        if (! (bool) app(SnsSettingService::class)->get(SnsSettingKey::ImageUploadBrowserShrink)) {
            return null;
        }
        $processor = app(ImageProcessor::class);

        return [
            'maxEdge' => self::maxEdge(),
            'passthroughBytes' => self::passthroughBytes(),
            'maxBytes' => UploadLimit::statedBytes(),
            'quality' => self::quality(),
            // An animated WebP is worth sending whole only where the processor keeps its frames.
            'keepsFrames' => $processor->preservesAnimation(),
        ];
    }

    /** The per-side limit is the in-process processor's; the sidecar has none to clamp to. */
    public static function quality(): float
    {
        return (float) ((int) config('openpne.images.browser_shrink.jpeg_quality') / 100);
    }

    public static function maxEdge(): int
    {
        $edge = (int) config('openpne.images.browser_shrink.max_edge');
        $side = app(ImageProcessor::class)->intake()->sideLimit();

        return $side === null ? $edge : min($edge, $side);
    }

    public static function passthroughBytes(): int
    {
        return min((int) config('openpne.images.browser_shrink.passthrough_kb') * 1024, UploadLimit::statedBytes());
    }
}
