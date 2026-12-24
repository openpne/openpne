<?php

declare(strict_types=1);

namespace App\Files;

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;

/** The server's rules stay the gate; a picker that skipped this sends what it picked. */
final class ImageUploadPolicy
{
    /** A memory_limit said to hold less than this does not make a picture smaller still: 1024 px square. */
    private const LEAST_HELD = 1024 * 1024;

    /** @return array{accept: string, shrink: array{maxEdge: int, asPickedEdge: int, whole: array{side: int, pixels: int, jpegBytes: int, pngBytes: int}, pixels: array{most: int, row: int}, elongated: array{shortEdge: int, longEdge: int}, passthroughBytes: int, maxBytes: int, quality: float, keepsFrames: bool}|null, crop: array{maxBytes: int, quality: float}, attachmentMaxBytes: int} */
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
     * @return array{maxEdge: int, asPickedEdge: int, whole: array{side: int, pixels: int, jpegBytes: int, pngBytes: int}, pixels: array{most: int, row: int}, elongated: array{shortEdge: int, longEdge: int}, passthroughBytes: int, maxBytes: int, quality: float, keepsFrames: bool}|null
     */
    public static function shrink(): ?array
    {
        if (! (bool) app(SnsSettingService::class)->get(SnsSettingKey::ImageUploadBrowserShrink)) {
            return null;
        }
        $processor = app(ImageProcessor::class);

        return [
            'maxEdge' => self::maxEdge(),
            'asPickedEdge' => self::asPickedEdge(),
            'whole' => self::whole(),
            'pixels' => self::pixels(),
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

    /** The per-side limit is the in-process processor's; the sidecar has none to clamp to. $held is what memory_limit holds. */
    public static function maxEdge(?int $held = null): int
    {
        $edge = (int) config('openpne.images.browser_shrink.max_edge');
        $intake = app(ImageProcessor::class)->intake();
        $side = $intake->sideLimit();

        if ($side === null) {
            return $edge;
        }

        // A host whose memory does not hold the square at that edge keeps to the edge sent as picked.
        $pixels = min($intake->pixelLimit(), $held ?? ImageSourceLimit::heldPixels());

        return min($intake->pixelCost($edge, $edge, false) <= $pixels ? $edge : min($edge, self::asPickedEdge()), $side);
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
        $edge = self::maxEdge($held);
        $short = min((int) config('openpne.images.browser_shrink.elongated_short_edge'), $edge);
        $long = min((int) config('openpne.images.browser_shrink.elongated_long_edge'), $intake->sideLimit() ?? PHP_INT_MAX);

        while ($long > $edge && max($intake->pixelCost($short, $long, false), $intake->pixelCost($long, $short, false)) > $pixels) {
            $long -= 64;
        }

        return ['shortEdge' => $short, 'longEdge' => max($edge, $long)];
    }

    /** The longest side of a picture that is light enough to go up as the file the member picked. */
    public static function asPickedEdge(): int
    {
        return min((int) config('openpne.images.browser_shrink.as_picked_edge'), (int) config('openpne.images.browser_shrink.max_edge'), app(ImageProcessor::class)->intake()->sideLimit() ?? PHP_INT_MAX);
    }

    /**
     * What the processor decodes whole, and how heavy a picture written at its own size may come out
     * before it is scaled down instead.
     *
     * @return array{side: int, pixels: int, jpegBytes: int, pngBytes: int}
     */
    public static function whole(): array
    {
        $intake = app(ImageProcessor::class)->intake();

        return [
            'side' => min(UploadLimit::DEFAULT_DIMENSION, $intake->sideLimit() ?? PHP_INT_MAX),
            // Never the sidecar's own budget, which is more than a canvas holds on every phone.
            'pixels' => min(ImageSourceLimit::DEFAULT_GD_PIXELS, $intake->pixelLimit(), $intake->sideLimit() === null ? PHP_INT_MAX : ImageSourceLimit::heldPixels()),
            'jpegBytes' => min((int) config('openpne.images.browser_shrink.whole_jpeg_kb') * 1024, UploadLimit::statedBytes()),
            'pngBytes' => min((int) config('openpne.images.browser_shrink.whole_png_kb') * 1024, UploadLimit::statedBytes()),
        ];
    }

    /**
     * The most any picture sent may count, whatever its shape, a row at its width rounded up to `row`: the
     * processor's limit, and in process what memory_limit holds beside a picture as light as a shrunk one.
     *
     * @return array{most: int, row: int}
     */
    public static function pixels(?int $held = null): array
    {
        $intake = app(ImageProcessor::class)->intake();
        $held = $intake->sideLimit() === null ? PHP_INT_MAX : $held ?? ImageSourceLimit::heldPixels(sourceBytes: self::passthroughBytes());

        // The browser scales until it is within this, so it stays above what a single row counts.
        return ['most' => max(1024, min($intake->pixelLimit(), max(self::LEAST_HELD, $held))), 'row' => $intake->pixelCost(1, 1, false)];
    }

    public static function passthroughBytes(): int
    {
        return min((int) config('openpne.images.browser_shrink.passthrough_kb') * 1024, UploadLimit::statedBytes());
    }
}
