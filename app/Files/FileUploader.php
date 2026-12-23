<?php

namespace App\Files;

use App\Models\File;
use App\Support\Utf8;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The metadata row, the bytes and the canonical are written inside one DB transaction; a write
 * outside the database and the cache disk cannot join it, so both are compensated here rather than in
 * FileObserver — a rollback never fires the deleting event (docs/internals/file-storage.md, "Writing
 * an upload"). A cache disk that will not take the canonical does not fail the upload.
 */
class FileUploader
{
    public function __construct(
        private readonly FileStorage $storage,
        private readonly ImageProcessor $processor,
        private readonly ImageCache $cache,
    ) {}

    /**
     * @throws ImageProcessingException when the picture is refused; the caller converts it to a field validation error
     * @throws ImageProcessorUnavailableException when the processor is down; the caller converts it the same way
     */
    public function store(UploadedFile $upload, ?string $relatedType = null, ?int $relatedId = null, ?string $explicitVisibility = null): File
    {
        return $this->save($this->prepare($upload), $relatedType, $relatedId, $explicitVisibility);
    }

    /**
     * The slow part, before anything is saved, so a refusal costs no compensation.
     *
     * @throws ImageProcessingException
     * @throws ImageProcessorUnavailableException
     */
    public function prepare(UploadedFile $upload): PreparedUpload
    {
        $type = SniffedType::readAs($upload->getMimeType() ?? 'application/octet-stream');
        $format = $this->processor->intake()->canonicalFormat($type);

        // Only a raster is held in memory; anything else streams from the temp file.
        if ($format === null) {
            return PreparedUpload::of($upload, $type, (int) $upload->getSize(), null);
        }

        $bytes = (string) file_get_contents($upload->getRealPath());
        $canonical = $this->processor->process($bytes, $type, ImageSpec::canonical($format));

        if (strlen($canonical->bytes) > ImageSourceLimit::bytes()) {
            throw new ImageProcessingException(sprintf('The canonical is %d bytes, over the %d byte source limit.', strlen($canonical->bytes), ImageSourceLimit::bytes()));
        }

        // A raster's type is its canonical's, the one thing inline delivery ever answers; the stored
        // bytes keep their own container, which for a HEIC upload is not this. Their size is the
        // upload's as received, not the canonical's.
        return PreparedUpload::of($upload, ImageSpec::mimeFor($format), strlen($bytes), $canonical);
    }

    public function save(PreparedUpload $prepared, ?string $relatedType = null, ?int $relatedId = null, ?string $explicitVisibility = null): File
    {
        $file = new File([
            // Opaque, backend-agnostic storage key and URL token (collision is
            // caught by the files.name unique index).
            'name' => Str::random(40),
            'type' => $prepared->type,
            // An upload's name is not among the input ScrubMalformedInput reads.
            'original_filename' => Utf8::scrub($prepared->upload->getClientOriginalName()),
            'related_entity_type' => $relatedType,
            'related_entity_id' => $relatedId,
            // null = inherit visibility from the owner; an ownerless admin asset passes 'public' so
            // FilePolicy serves it (an ownerless file is otherwise fail-closed denied).
            'explicit_visibility' => $explicitVisibility,
            'byte_size' => $prepared->byteSize,
            'width' => $prepared->width,
            'height' => $prepared->height,
            'animated' => $prepared->animated,
        ]);

        $canonical = $prepared->canonical();
        $stream = fopen($prepared->upload->getRealPath(), 'rb');

        if ($stream === false) {
            throw new RuntimeException("Unable to open the uploaded file [{$file->name}].");
        }

        $saved = false;

        try {
            DB::transaction(function () use ($file, $stream, $canonical, &$saved): void {
                $file->save();
                // The row now owns its unique name, so the storage key is ours to
                // clean up if a later step fails.
                $saved = true;

                // Published (best-effort) before the bytes, so a storage failure is the only thing left to undo.
                if ($canonical !== null) {
                    $this->cache->putCanonical($file, $canonical);
                }

                $this->storage->writeStream($file, $stream);
            });
        } catch (Throwable $e) {
            // Compensate only when the row was saved: if save() itself failed on the `name` unique
            // index the key belongs to a pre-existing file, whose bytes and cache must not be deleted.
            if ($saved) {
                $this->undo($file);
            }

            throw $e;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $file;
    }

    /** Best-effort, after the transaction that saved $file has rolled back. */
    public function undo(File $file): void
    {
        rescue(function () use ($file): void {
            // A row still there was committed: the connection can drop before the commit's answer arrives. Locking, to
            // wait for a commit the server has not finished.
            if (File::query()->whereKey($file->getKey())->lockForUpdate()->value('id') === null) {
                $this->storage->delete($file);
            }
        });
        // Drawn again on the first view if the file stays.
        $this->cache->purge($file);
    }
}
