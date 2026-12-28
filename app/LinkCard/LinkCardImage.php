<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Files\FileUploader;
use App\Files\ImageProcessorUnavailableException;
use App\Files\SniffedType;
use App\Files\UploadLimit;
use App\Models\File;
use App\Outbound\OutboundException;
use App\Outbound\OutboundLimit;
use App\Outbound\SafeHttpFetcher;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Copies a card's image into a local File rather than hot-linking it. The byte cap, the sniffed type
 * and the header dimensions are checked before the decode, so an in-process decoder allocates at most
 * one bounded frame (docs/internals/link-cards.md, "The image is copied, and the order of checks is
 * the safety").
 */
final class LinkCardImage
{
    /**
     * Not a morph alias, deliberately: `link_card` resolves to no model, and `FilePolicy` denies a
     * related entity it cannot resolve, so the generic file route refuses these bytes whatever else
     * changes.
     */
    public const RELATED_TYPE = 'link_card';

    /**
     * Every picture ever stored for the card, not the one `image_file_id` points at: a fetch cut short
     * between its write and its delete of the replaced picture leaves one. Call it after the write that
     * breaks a fetch's fence (the row's delete or conversion), so a picture stored meanwhile is swept
     * here or deleted by that worker at its fence.
     */
    public static function deleteAllFor(int $linkCardId): void
    {
        $pictures = File::query()
            // Both halves, always: this deletes bytes, and the id alone would take another entity's
            // picture that happens to share it.
            ->where('related_entity_type', self::RELATED_TYPE)
            ->where('related_entity_id', $linkCardId)
            ->get();

        foreach ($pictures as $picture) {
            $picture->delete();
        }
    }

    /**
     * The one picture a completed refetch replaced. Both halves again: the pointer is not trusted,
     * since by now the id may name a picture that was never this card's.
     */
    public static function deleteGeneration(int $fileId, int $linkCardId): void
    {
        File::query()
            ->whereKey($fileId)
            ->where('related_entity_type', self::RELATED_TYPE)
            ->where('related_entity_id', $linkCardId)
            ->first()
            ?->delete();
    }

    /** Formats the card renders. SVG is absent deliberately: it is a document, not a picture. */
    private const ACCEPTED = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly SafeHttpFetcher $fetcher,
        private readonly FileUploader $uploader,
        /**
         * Where fetched bytes are staged before the uploader takes them; the system temp directory
         * unless told otherwise. Injectable so a test can watch a directory it owns: the staged names
         * say nothing about which process wrote them, so counting them anywhere shared counts every
         * other test worker's in-flight files too.
         */
        private readonly ?string $stagingDir = null,
    ) {}

    /**
     * Null whenever the image cannot be had; a card without a picture is still a useful card, so
     * only a processor outage (ImageProcessorUnavailableException) and a host that has used up its time are
     * let through, as the picture can be had later.
     *
     *
     * @param  float|null  $deadline  The job's remaining budget.
     * @return array{file: File, width: int, height: int}|null
     *
     * @throws OutboundException when it is resting
     */
    public function import(string $url, int $linkCardId, ?float $deadline = null): ?array
    {
        try {
            $response = $this->fetcher->get($url, $this->maxBytes(), $deadline);
        } catch (OutboundException $e) {
            if ($e->isResting()) {
                throw $e;
            }

            return null;
        }

        // A truncated image is not an image: unlike HTML, where the useful part comes first, a
        // cut-short download decodes to nothing or to garbage.
        if ($response->status !== 200 || $response->truncated || $response->body === '') {
            return null;
        }

        $mime = $this->mediaTypeOf($response->body);

        if ($mime === null) {
            return null;
        }

        $dimensions = $this->headerDimensions($response->body);

        if ($dimensions === null || ! $this->withinLimit($dimensions)) {
            return null;
        }

        // Only now, with the size known bounded, is the upload's canonical re-encode (the decode) safe.
        return $this->store($response->body, $mime, $dimensions, $linkCardId);
    }

    /**
     * Content-Type is a claim by the far end; finfo reads the actual signature. A file served as
     * `image/png` that is really something else must not become a stored image.
     */
    private function mediaTypeOf(string $bytes): ?string
    {
        $mime = SniffedType::ofBytes($bytes);

        return is_string($mime) && isset(self::ACCEPTED[$mime]) ? $mime : null;
    }

    /**
     * Width and height read from the image header, without decoding the pixels.
     *
     * getimagesizefromstring parses the header only, which is precisely why it runs before any
     * decode: it is the cheap look that lets an oversized image be refused for free.
     *
     * @return array{int, int}|null
     */
    private function headerDimensions(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
            return null;
        }

        return [(int) $info[0], (int) $info[1]];
    }

    /**
     * @param  array{int, int}  $dimensions
     */
    private function withinLimit(array $dimensions): bool
    {
        $side = UploadLimit::dimension();
        $pixels = OutboundLimit::of('max_image_pixels', 4_000_000);

        // Both, because either alone leaves a hole: a long, thin strip can stay under the pixel
        // limit, and a square within the side limit can go over it.
        return $dimensions[0] <= $side
            && $dimensions[1] <= $side
            && $pixels >= $dimensions[0] * $dimensions[1];
    }

    /**
     * @param  array{int, int}  $dimensions
     * @return array{file: File, width: int, height: int}|null
     */
    private function store(string $bytes, string $mime, array $dimensions, int $linkCardId): ?array
    {
        $path = tempnam($this->stagingDir ?? sys_get_temp_dir(), 'linkcard');

        if ($path === false) {
            return null;
        }

        try {
            if (@file_put_contents($path, $bytes) === false) {
                return null;
            }

            // `test: true` skips the was-this-really-uploaded check, which is about PHP's upload
            // machinery; everything downstream, the canonical re-encode included, is the path a
            // member upload takes.
            $upload = new UploadedFile($path, 'link-card.'.self::ACCEPTED[$mime], $mime, null, true);

            // Deliberately no explicit visibility: a card attaches to friends-only bodies as readily
            // as open ones and the source URL is no evidence otherwise, so the row stays fail-closed
            // and is served only through `LinkCardImageController`.
            $file = $this->uploader->store($upload, relatedType: self::RELATED_TYPE, relatedId: $linkCardId);

            return ['file' => $file, 'width' => $dimensions[0], 'height' => $dimensions[1]];
        } catch (ImageProcessorUnavailableException $e) {
            // An outage is not "no picture": left to the job, which asks for the picture again later.
            throw $e;
        } catch (Throwable) {
            return null;
        } finally {
            // The temp file is this class's to clean up on every path, including the failures above.
            @unlink($path);
        }
    }

    private function maxBytes(): int
    {
        return OutboundLimit::of('max_image_bytes', 5 * 1024 * 1024);
    }
}
