<?php

declare(strict_types=1);

namespace App\Files;

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;

/** The server's rules stay the gate; a picker that skipped this sends what it picked. */
final class ImageUploadPolicy
{
    /** @return array{accept: string, shrink: array{maxEdge: int, elongated: array{shortEdge: int, longEdge: int}, passthroughBytes: int, maxBytes: int, quality: float, keepsFrames: bool}|null, crop: array{maxBytes: int, quality: float}, attachmentMaxBytes: int} */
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
     * is shrunk.
     *
     * @return array{maxEdge: int, elongated: array{shortEdge: int, longEdge: int}, passthroughBytes: int, maxBytes: int, quality: float, keepsFrames: bool}|null
     */
    public static function shrink(): ?array
    {
        if (! (bool) app(SnsSettingService::class)->get(SnsSettingKey::ImageUploadBrowserShrink)) {
            return null;
        }
        $processor = app(ImageProcessor::class);

        return [
            'maxEdge' => self::maxEdge(),
            'elongated' => self::elongated(),
            'passthroughBytes' => self::passthroughBytes(),
            'maxBytes' => UploadLimit::statedBytes(),
            'quality' => self::quality(),
            // An animated WebP is worth sending whole only where the processor keeps its frames.
            'keepsFrames' => $processor->preservesAnimation(),
        ];
    }

    /** The canvas's 0..1, from the config's 0..100. */
    public static function quality(): float
    {
        return (float) ((int) config('openpne.images.browser_shrink.jpeg_quality') / 100);
    }

    /** The per-side limit is the in-process processor's; the sidecar has none to clamp to. */
    public static function maxEdge(): int
    {
        $edge = (int) config('openpne.images.browser_shrink.max_edge');
        $side = app(ImageProcessor::class)->intake()->sideLimit();

        return $side === null ? $edge : min($edge, $side);
    }

    /**
     * The long side is brought down to what the processor decodes at that short side, whichever way
     * the picture lies, but never under maxEdge(), which bounds it anyway. In process, that is also what
     * memory_limit holds ($held), as the pixel limit may be set above it.
     *
     * @return array{shortEdge: int, longEdge: int}
     */
    public static function elongated(?int $held = null): array
    {
        $intake = app(ImageProcessor::class)->intake();
        $pixels = $intake->sideLimit() === null ? $intake->pixelLimit() : min($intake->pixelLimit(), $held ?? ImageSourceLimit::heldPixels());
        $edge = self::maxEdge();
        $short = min((int) config('openpne.images.browser_shrink.elongated_short_edge'), $edge);
        $long = min((int) config('openpne.images.browser_shrink.elongated_long_edge'), $intake->sideLimit() ?? PHP_INT_MAX);

        while ($long > $edge && max($intake->pixelCost($short, $long, false), $intake->pixelCost($long, $short, false)) > $pixels) {
            $long -= 64;
        }

        return ['shortEdge' => $short, 'longEdge' => max($edge, $long)];
    }

    public static function passthroughBytes(): int
    {
        return min((int) config('openpne.images.browser_shrink.passthrough_kb') * 1024, UploadLimit::statedBytes());
    }
}
