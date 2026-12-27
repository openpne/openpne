<?php

namespace App\Files;

use App\Models\File;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every variant is drawn from the canonical, the full-size re-encode kept at the `w_h` key, so the
 * stored bytes are decoded once per file and a variant never reads them (docs/internals/images.md,
 * "files.width / files.height"). A refused canonical leaves a marker beside its key, and a miss on a
 * marked file is answered from the marker without decoding again.
 */
class ImageCache
{
    private const MARKER = 'w_h.failed';

    public function __construct(
        private readonly FileStorage $storage,
        private readonly ImageProcessor $processor,
        private readonly ?string $lockDirectory = null,
    ) {}

    /**
     * $maxBytes bounds the read of the stored bytes and of a canonical hit: a file that outgrows it is
     * refused with ImageBytesOverLimitException rather than read. A variant hit is served unbounded,
     * its bytes having been produced here to a whitelisted size.
     *
     * @throws CanonicalUnavailableException
     * @throws ImageProcessingException when the processor refuses to draw the variant from the canonical
     * @throws ImageProcessorUnavailableException
     */
    public function bytes(File $file, ImageTransform $transform, string $format, ?int $maxBytes = null): string
    {
        if ($transform->isRaw()) {
            return $this->canonical($file, $maxBytes);
        }

        $key = $transform->cacheKey($file->name, $format);

        if (($hit = $this->hit($key)) !== null) {
            return $hit;
        }

        $spec = $transform->square
            ? ImageSpec::cover((int) $transform->width, (int) $transform->height, $format)
            : ImageSpec::fit((int) $transform->width, (int) $transform->height, $format);

        // Not gated on files.animated here: the controller answers 404 for a file not known to animate.
        if ($transform->animated) {
            $spec = $spec->animated();
        }

        $lock = $this->lock();

        // A waiter reads only its own variant: a canonical's marker is judged by canonicalWithin(), after its hit.
        return $lock->run(
            'v',
            $key,
            fn (): ?string => $this->hit($key),
            fn (): string => $this->drawVariant($file, $key, $spec, $maxBytes, $lock),
            fn (): bool => $this->holds($key),
        );
    }

    /**
     * An empty file is a miss: a power cut can keep the rename of a publish and lose the bytes written before it
     * (docs/internals/images.md, "What a power cut leaves").
     */
    private function hit(string $key): ?string
    {
        $bytes = $this->disk()->exists($key) ? $this->disk()->get($key) : null;

        return $bytes === '' ? null : $bytes;
    }

    private function holds(string $key): bool
    {
        return $this->disk()->exists($key) && $this->disk()->size($key) > 0;
    }

    private function drawVariant(File $file, string $key, ImageSpec $spec, ?int $maxBytes, ImageDrawLock $lock): string
    {
        $bytes = $this->processor->process($this->canonicalWithin($file, $maxBytes, $lock), $file->type, $spec)->bytes;
        $this->publishOrReport($key, $bytes);

        // Read after the publish, not before: a delete that committed while the variant was being drawn has already purged, and nothing else would remove this one (docs/internals/file-storage.md, "Deleting a file").
        if (! File::query()->whereKey($file->getKey())->exists()) {
            $this->purge($file);
        }

        return $bytes;
    }

    /**
     * The canonical bytes of $file, generated from the stored bytes on a miss. $maxBytes is the
     * caller's own budget for that read and never widens ImageSourceLimit; a source over the caller's
     * budget but within the limit is refused for this call only, without a marker.
     *
     * @throws CanonicalUnavailableException
     * @throws ImageBytesOverLimitException
     * @throws ImageProcessorUnavailableException
     */
    public function canonical(File $file, ?int $maxBytes = null): string
    {
        return $this->canonicalWithin($file, $maxBytes, null);
    }

    /** $lock carries the deadline of the variant this canonical is drawn for, so the two waits share it. */
    private function canonicalWithin(File $file, ?int $maxBytes, ?ImageDrawLock $lock): string
    {
        $find = fn (): ?string => $this->canonicalHit($file, $maxBytes);

        if (($found = $find()) !== null) {
            return $found;
        }

        return ($lock ?? $this->lock())->run(
            'c',
            $this->canonicalKey($file),
            $find,
            fn (): string => $this->generate($file, $maxBytes, strict: false, discard: false)->bytes,
            fn (): bool => $this->hasCanonical($file) || $this->disk()->exists($this->markerKey($file)),
        );
    }

    /**
     * @throws CanonicalUnavailableException
     * @throws ImageBytesOverLimitException
     */
    private function canonicalHit(File $file, ?int $maxBytes): ?string
    {
        $disk = $this->disk();
        $key = $this->canonicalKey($file);

        if ($disk->exists($key) && ($cached = $this->cached($file, $key, $maxBytes)) !== null) {
            return $cached;
        }

        $marker = $this->markerKey($file);

        if ($disk->exists($marker)) {
            throw new CanonicalUnavailableException("File [{$file->id}] was refused: ".(string) $disk->get($marker));
        }

        return null;
    }

    /** No caller of bytes() or canonical() holds a write transaction, the holder's own writes otherwise waiting on it (docs/internals/images.md, "Drawing once"). */
    private function lock(): ImageDrawLock
    {
        return new ImageDrawLock($this->lockDirectory ?? storage_path('framework/image-locks'));
    }

    /**
     * The operator's warm: it neither serves a hit nor honours a marker, the caller having decided
     * both, and a cache disk that refuses the write is an error here, unlike on a read.
     *
     * @throws CanonicalUnavailableException
     * @throws ImageCachePublishException
     * @throws ImageProcessorUnavailableException
     */
    public function warm(File $file): ProcessedImage
    {
        return $this->generate($file, null, strict: true, discard: false);
    }

    /**
     * Every derived file of $file, older encoders included, is discarded only once the new canonical
     * or verdict is in hand, so stored bytes that cannot be read leave the old ones in place.
     *
     * @throws CanonicalUnavailableException
     * @throws ImageCachePublishException
     * @throws ImageProcessorUnavailableException
     */
    public function rebuild(File $file): ProcessedImage
    {
        return $this->generate($file, null, strict: true, discard: true);
    }

    /**
     * @throws CanonicalUnavailableException
     * @throws ImageBytesOverLimitException
     * @throws ImageCachePublishException
     * @throws ImageProcessorUnavailableException
     */
    private function generate(File $file, ?int $maxBytes, bool $strict, bool $discard): ProcessedImage
    {
        $limit = ImageSourceLimit::bytes();
        $budget = $maxBytes === null ? $limit : min($maxBytes, $limit);

        try {
            $bytes = $this->original($file, $budget);
        } catch (ImageBytesOverLimitException $e) {
            if ($budget < $limit) {
                throw $e;
            }

            return $this->refuse($file, "over the {$limit} byte source limit", $strict, $discard);
        }

        try {
            $processed = $this->processor->process($bytes, $file->type, ImageSpec::canonical($this->format($file)));
        } catch (ImageProcessingException $e) {
            return $this->refuse($file, $e->getMessage(), $strict, $discard);
        }

        // A canonical is itself the input of every variant, so it is held to the same source limit.
        if (strlen($processed->bytes) > $limit) {
            return $this->refuse($file, 'canonical of '.strlen($processed->bytes)." bytes, over the {$limit} byte source limit", $strict, $discard);
        }

        if ($discard) {
            $this->purge($file);
        }

        $this->store($this->canonicalKey($file), $processed->bytes, $strict);

        if ($strict && ! $discard) {
            $this->forgetRefusal($file);
        }

        // A view's write, reported and not thrown: the picture is served whether or not the row took its facts.
        if (! $strict) {
            rescue(fn (): bool => ImageFacts::record($file, $processed));
        }

        return $processed;
    }

    /**
     * A cache hit read to the caller's budget, so an understated row cannot put an unbounded object in
     * memory; null when the key vanished between exists() and the read or the file is empty, which the caller treats as a miss.
     */
    private function cached(File $file, string $key, ?int $maxBytes): ?string
    {
        $disk = $this->disk();

        if ($maxBytes === null) {
            return $this->hit($key);
        }

        $stream = $disk->readStream($key);

        if ($stream === null) {
            return null;
        }

        try {
            $bytes = (string) stream_get_contents($stream, max($maxBytes, 0) + 1);
        } finally {
            fclose($stream);
        }

        if (strlen($bytes) > $maxBytes) {
            throw new ImageBytesOverLimitException(
                "The canonical of file [{$file->id}] outgrows the {$maxBytes} byte budget of this read.",
            );
        }

        return $bytes === '' ? null : $bytes;
    }

    /**
     * Write-through from an upload: the canonical FileUploader already produced. A cache disk that
     * refuses it is reported, not a reason to refuse the upload; the first view regenerates it.
     */
    public function putCanonical(File $file, ProcessedImage $processed): void
    {
        $this->publishOrReport($this->canonicalKey($file), $processed->bytes);
    }

    /**
     * Remove every cached variant, canonical and marker of $file (idempotent; true when none exist). False, never an
     * exception, when the disk refused or a publish or another purge of the directory overlapped this one.
     */
    public function purge(File $file): bool
    {
        try {
            return $this->disk()->deleteDirectory(ImageTransform::directory($file->name));
        } catch (Throwable) {
            // The adapter turns only its own refusal into false; an entry vanishing under its walk throws from SPL.
            return false;
        }
    }

    /**
     * Removes what no view reads again: the files of encoders no longer in use, and what a write that never
     * ended left. With $madeBefore, a timestamp, also a canonical made earlier than it, which is only read to
     * show the picture at its full size or to draw a size it does not have yet, and is made again then; one
     * whose stored bytes are gone stays, being the only copy.
     *
     * @return array{files: int, bytes: int, failed: int}
     */
    public function prune(File $file, ?int $madeBefore, bool $dryRun): array
    {
        $disk = $this->disk();
        $pruned = ['files' => 0, 'bytes' => 0, 'failed' => 0];
        $root = ImageTransform::directory($file->name);

        foreach ($disk->directories($root) as $generation) {
            foreach ($disk->directories($generation) as $encoder) {
                $current = ImageTransform::isCurrentEncoder(substr($encoder, strlen($root) + 1));
                $paths = array_filter(
                    $disk->allFiles($encoder),
                    fn (string $path): bool => ! $current || $this->isLeftOver($path) || ($madeBefore !== null && $this->isOldCanonical($file, $path, $madeBefore)),
                );

                if ($paths === []) {
                    continue;
                }

                $bytes = array_sum(array_map(fn (string $path): int => $disk->size($path), $paths));

                if (! $dryRun && ! ($current ? $disk->delete($paths) : $disk->deleteDirectory($encoder))) {
                    $pruned['failed'] += count($paths);

                    continue;
                }

                $pruned['files'] += count($paths);
                $pruned['bytes'] += $bytes;
            }

            // Left empty by the loop above once every encoder of the generation is gone.
            if (! $dryRun && $disk->directories($generation) === [] && $disk->files($generation) === []) {
                $disk->deleteDirectory($generation);
            }
        }

        return $pruned;
    }

    /** A publish renames its temporary file at once, so one a day old belongs to a process that died. */
    private function isLeftOver(string $path): bool
    {
        return str_starts_with(basename($path), '.tmp-') && $this->disk()->lastModified($path) < now()->subDay()->getTimestamp();
    }

    private function isOldCanonical(File $file, string $path, int $madeBefore): bool
    {
        return pathinfo($path, PATHINFO_FILENAME) === 'w_h' && ! str_ends_with($path, self::MARKER)
            && $this->disk()->lastModified($path) < $madeBefore
            && $this->storage->exists($file);
    }

    public function hasCanonical(File $file): bool
    {
        return $this->holds($this->canonicalKey($file));
    }

    /** The canonical's length on the disk, or null when there is none or the adapter cannot say. */
    public function canonicalSize(File $file): ?int
    {
        try {
            return $this->disk()->size($this->canonicalKey($file));
        } catch (Throwable) {
            return null;
        }
    }

    public function refusal(File $file): ?string
    {
        $marker = $this->markerKey($file);

        return $this->disk()->exists($marker) ? (string) $this->disk()->get($marker) : null;
    }

    /** The marker and the favicon verdicts drawn from it (App\Files\AppIcon), so a retry re-judges both. */
    private function forgetRefusal(File $file): void
    {
        $disk = $this->disk();

        if (! $disk->exists($this->markerKey($file))) {
            return;
        }

        $disk->delete($this->markerKey($file));

        foreach ($disk->files(ImageTransform::encoderPrefix($file->name)) as $path) {
            if (str_ends_with($path, '.refused')) {
                $disk->delete($path);
            }
        }
    }

    /**
     * Written to a sibling temp key and moved into place: the local adapter writes the final path in
     * place and readers take no lock, so a plain put can be read half-written and cached as a hit. Every
     * derived file on this disk that a browser may receive goes through here.
     *
     * @throws ImageCachePublishException
     */
    public function publish(string $key, string $bytes): void
    {
        $disk = $this->disk();
        $temp = dirname($key).'/.tmp-'.Str::random(16);

        try {
            if (! $disk->put($temp, $bytes)) {
                throw new ImageCachePublishException("The image cache refused to write [{$temp}].");
            }

            if (! $disk->move($temp, $key)) {
                $disk->delete($temp);

                throw new ImageCachePublishException("The image cache refused to move [{$temp}] into place.");
            }
        } catch (ImageCachePublishException $e) {
            throw $e;
        } catch (Throwable $e) {
            // The adapter throws for a missing directory it cannot create, and returns false for the rest.
            throw new ImageCachePublishException("The image cache refused [{$key}]: ".$e->getMessage(), 0, $e);
        }
    }

    /** On a read path the bytes in hand are still the answer; a cache disk failure is reported, not served as an error. */
    public function publishOrReport(string $key, string $bytes): void
    {
        try {
            $this->publish($key, $bytes);
        } catch (ImageCachePublishException $e) {
            report($e);
        }
    }

    private function refuse(File $file, string $reason, bool $strict, bool $discard): never
    {
        if ($discard) {
            $this->purge($file);
        }

        $this->store($this->markerKey($file), $reason, $strict);

        throw new CanonicalUnavailableException("File [{$file->id}] was refused: {$reason}");
    }

    private function store(string $key, string $bytes, bool $strict): void
    {
        $strict ? $this->publish($key, $bytes) : $this->publishOrReport($key, $bytes);
    }

    private function canonicalKey(File $file): string
    {
        return ImageTransform::raw()->cacheKey($file->name, $this->format($file));
    }

    private function markerKey(File $file): string
    {
        return ImageTransform::encoderPrefix($file->name).'/'.self::MARKER;
    }

    private function format(File $file): string
    {
        return $file->imageFormat() ?? throw new ImageProcessingException("File [{$file->id}] of type [{$file->type}] is not a raster image.");
    }

    private function original(File $file, ?int $maxBytes = null): string
    {
        $stream = $this->storage->readStream($file);

        try {
            if ($maxBytes === null) {
                return (string) stream_get_contents($stream);
            }

            // One byte past the budget settles whether the file fits, and max() keeps a spent
            // budget from reaching stream_get_contents as its read-it-all sentinel.
            $bytes = (string) stream_get_contents($stream, max($maxBytes, 0) + 1);

            if (strlen($bytes) > $maxBytes) {
                throw new ImageBytesOverLimitException(
                    "The stored bytes of file [{$file->id}] outgrow the {$maxBytes} byte budget of this read.",
                );
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    private function disk(): Filesystem
    {
        return Storage::disk(config('openpne.images.cache_disk'));
    }
}
