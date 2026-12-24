<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Files\CanonicalUnavailableException;
use App\Files\ImageBytesOverLimitException;
use App\Files\ImageCache;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\ImageTransform;
use App\Models\File;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * Authorization is the calling tool's: the pictures handed here are already ones the caller may see.
 */
trait AnswersWithImages
{
    private const SIZES = ['thumbnail', 'original'];

    /** Must stay a rung of config openpne.images.allowed_sizes, or transformFor() answers null. */
    private const THUMBNAIL = 'w640_h640';

    /** ImageTransform::isRaw() reads this geometry as the canonical: the full-size re-encode, never the stored bytes. */
    private const ORIGINAL = 'w_h';

    private const MAX_BYTES = 8 * 1024 * 1024;

    private const NO_THUMBNAIL = 'This site does not offer the thumbnail size these tools ask for. Ask for size=original.';

    /** English like every other message on this wire; the translated userMessage() is for the web forms. */
    private const PROCESSOR_DOWN = 'Image processing is temporarily unavailable. Try again in a moment.';

    private const ALL_REFUSED = 'The picture(s) asked for cannot be drawn: the site could not process the stored bytes.';

    /** Never a geometry built by hand: fromGeometry() is where the size whitelist is applied. */
    protected function transformFor(?string $size): ?ImageTransform
    {
        return ImageTransform::fromGeometry(($size ?? 'thumbnail') === 'original' ? self::ORIGINAL : self::THUMBNAIL);
    }

    /**
     * @param  list<array{0: int, 1: File, 2: int}>  $targets  number, file and attachment id of each picture to answer with
     */
    protected function answerWithImages(ImageCache $cache, ImageTransform $transform, array $targets): Response|ResponseFactory
    {
        // The stored sizes, which a canonical can exceed: a first cut, not the measure. They say nothing of the thumbnails drawn from them.
        $declared = array_sum(array_map(fn (array $target): int => (int) $target[1]->byte_size, $targets));

        if ($transform->isRaw() && $declared > self::MAX_BYTES) {
            return $this->tooLarge();
        }

        $images = [];
        $described = [];
        $read = 0;

        foreach ($targets as [$number, $file, $id]) {
            // byte_size can disagree with the bytes it describes, so what is left of the cap goes down
            // with the request and a row understating its file stops the read rather than the answer.
            try {
                $bytes = $cache->bytes(
                    $file,
                    $transform,
                    (string) $file->imageFormat(),
                    // A thumbnail's own size is what counts, so the picture it is drawn from may be as large as its row says.
                    maxBytes: $transform->isRaw() ? self::MAX_BYTES - $read : max(self::MAX_BYTES - $read, (int) $file->byte_size),
                );
            } catch (ImageBytesOverLimitException) {
                return $this->tooLarge();
            } catch (CanonicalUnavailableException|ImageProcessingException) {
                // A picture the processor refused, as a canonical or as this variant, is reported in
                // its slot; the others still answer.
                $described[] = ['number' => $number, 'id' => $id, 'unavailable' => true];

                continue;
            } catch (ImageProcessorUnavailableException) {
                return Response::error(self::PROCESSOR_DOWN);
            }

            $read += strlen($bytes);

            // The only bound on a cached thumbnail, which ImageCache serves without reading maxBytes.
            if ($read > self::MAX_BYTES) {
                return $this->tooLarge();
            }

            // Measured off the returned bytes, not off the file row, whose size is the source's.
            $size = @getimagesizefromstring($bytes);
            [$width, $height] = $size !== false && $size[0] > 0 && $size[1] > 0 ? [(int) $size[0], (int) $size[1]] : [null, null];

            $images[] = Response::image($bytes, (string) $file->type);
            $described[] = [
                'number' => $number,
                'id' => $id,
                'width' => $width,
                'height' => $height,
                'mimeType' => (string) $file->type,
                'byteSize' => strlen($bytes),
            ];
        }

        // Nothing drawable is an error, not an empty success a caller could read as "no such picture".
        if ($images === [] && $described !== []) {
            return Response::error(self::ALL_REFUSED);
        }

        return Response::make($images)->withStructuredContent(['images' => $described]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Bytes of pictures in one answer' => self::MAX_BYTES];
    }

    private function tooLarge(): Response
    {
        return Response::error(
            'These pictures come to more than the '.intdiv(self::MAX_BYTES, 1024 * 1024)
            .' MB one call may return. Ask for size=thumbnail, which also reports the ids, or for a single one with image_id.',
        );
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'images' => $schema->array()->items($schema->anyOf([
                $schema->object([
                    'number' => $schema->integer()->required(),
                    'id' => $schema->integer()->required(),
                    'width' => $schema->integer()->nullable()->required(),
                    'height' => $schema->integer()->nullable()->required(),
                    'mimeType' => $schema->string()->required(),
                    'byteSize' => $schema->integer()->required(),
                ]),
                $schema->object([
                    'number' => $schema->integer()->required(),
                    'id' => $schema->integer()->required(),
                    'unavailable' => $schema->boolean()->enum([true])->required(),
                ]),
            ]))->required(),
        ];
    }
}
