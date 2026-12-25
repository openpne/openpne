<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Files\CanonicalUnavailableException;
use App\Files\ImageBytesOverLimitException;
use App\Files\ImageCache;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Files\ImageTransform;
use App\Files\StoredBytesMissingException;
use App\Models\File;
use App\Models\Member;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/**
 * Authorization is the calling tool's: it passes the gate of the post the pictures hang on, and looks
 * a comment or a reply up within that post, before it hands their rows here.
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

    private const ALL_REFUSED = 'The picture(s) asked for cannot be drawn: the stored bytes are missing, or the site could not process them.';

    /** @return array<string, list<string>> the arguments every one of these tools takes, beside those naming the post */
    protected function pictureRules(): array
    {
        return [
            'size' => ['sometimes', 'string', 'in:'.implode(',', self::SIZES)],
            'number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'image_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    protected function sizeArgument(JsonSchema $schema): Type
    {
        return $schema->string()->enum(self::SIZES)->default('thumbnail')
            ->description('thumbnail: fitted into a 640px box, which is enough to see what a picture is and a fraction of the context the original costs. original: the full-size re-encode the site keeps of the upload (never the uploaded bytes themselves) — ask for it only when the detail decides something.');
    }

    /**
     * The attachment rows of one post, in the order it draws them.
     *
     * @param  HasMany<covariant Model, covariant Model>  $slots  a relation whose rows have `number` and `file`
     * @return list<array{0: int, 1: File|null, 2: int}>
     */
    protected function slotRows(HasMany $slots): array
    {
        return $slots->with('file')->get()
            ->map(fn (Model $slot): array => [(int) $slot->getAttribute('number'), $slot->getRelation('file'), (int) $slot->getKey()])
            ->values()
            ->all();
    }

    /**
     * A named number or id with no picture to draw is refused rather than answered empty, so the
     * numbers cannot be walked to count what a post carries; a row that is not a picture is passed
     * over either way, named or not.
     *
     * @param  list<array{0: int, 1: File|null, 2: int}>  $rows  number, file and attachment id
     * @param  array<string, mixed>  $validated  by pictureRules()
     */
    protected function answerWithChosen(ImageCache $cache, Member $member, array $rows, array $validated): Response|ResponseFactory
    {
        $transform = $this->transformFor($validated['size'] ?? null);
        if ($transform === null) {
            return Response::error(self::NO_THUMBNAIL);
        }

        $number = isset($validated['number']) ? (int) $validated['number'] : null;
        $imageId = isset($validated['image_id']) ? (int) $validated['image_id'] : null;
        $targets = [];

        foreach ($rows as [$position, $file, $id]) {
            if (($number !== null && $position !== $number) || ($imageId !== null && $id !== $imageId)) {
                continue;
            }

            // Belt: the caller has passed the post's own gate, and a denial by FilePolicy takes the
            // whole answer rather than dropping a picture from it.
            if ($file !== null && ! Gate::forUser($member)->allows('view', $file)) {
                return $this->refused();
            }

            if ($file === null || $file->imageFormat() === null) {
                continue;
            }

            $targets[] = [$position, $file, $id];
        }

        return ($number !== null || $imageId !== null) && $targets === []
            ? $this->refused()
            : $this->answerWithImages($cache, $transform, $targets, self::nameOf($validated));
    }

    /**
     * The post as the caller named it, "diary_id 3, comment_id 5".
     *
     * @param  array<string, mixed>  $validated
     */
    private static function nameOf(array $validated): string
    {
        $ids = array_filter($validated, static fn (mixed $value, string $key): bool => $value !== null && $key !== 'image_id' && str_ends_with($key, '_id'), ARRAY_FILTER_USE_BOTH);

        return implode(', ', array_map(static fn (string $key, mixed $id): string => $key.' '.(int) $id, array_keys($ids), $ids));
    }

    /** Never a geometry built by hand: fromGeometry() is where the size whitelist is applied. */
    protected function transformFor(?string $size): ?ImageTransform
    {
        return ImageTransform::fromGeometry(($size ?? 'thumbnail') === 'original' ? self::ORIGINAL : self::THUMBNAIL);
    }

    /**
     * @param  list<array{0: int, 1: File, 2: int}>  $targets  number, file and attachment id of each picture to answer with
     * @param  string  $post  whose pictures they are
     */
    protected function answerWithImages(ImageCache $cache, ImageTransform $transform, array $targets, string $post): Response|ResponseFactory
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
                $images[] = Response::text("Picture {$number} of {$post} (image_id {$id}) cannot be shown.");
                $described[] = ['number' => $number, 'id' => $id, 'unavailable' => true];

                continue;
            } catch (ImageProcessorUnavailableException) {
                return Response::error(self::PROCESSOR_DOWN);
            } catch (StoredBytesMissingException $e) {
                // Lost, or taken off its post since the rows were read. A line and no trace, as a post can hold many.
                Log::warning($e->getMessage());
                $images[] = Response::text("Picture {$number} of {$post} (image_id {$id}) cannot be shown.");
                $described[] = ['number' => $number, 'id' => $id, 'unavailable' => true];

                continue;
            }

            $read += strlen($bytes);

            // The only bound on a cached thumbnail, which ImageCache serves without reading maxBytes.
            if ($read > self::MAX_BYTES) {
                return $this->tooLarge();
            }

            // Measured off the returned bytes, not off the file row, whose size is the source's.
            $size = @getimagesizefromstring($bytes);
            [$width, $height] = $size !== false && $size[0] > 0 && $size[1] > 0 ? [(int) $size[0], (int) $size[1]] : [null, null];

            // Beside the picture itself: a client may keep the structured part from its model, which then takes one post's picture for another's.
            $images[] = Response::text("Picture {$number} of {$post} (image_id {$id}):");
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
        if ($read === 0 && $described !== []) {
            return Response::error(self::ALL_REFUSED);
        }

        return Response::make($images === [] ? [Response::text('No pictures.')] : $images)->withStructuredContent(['images' => $described]);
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
