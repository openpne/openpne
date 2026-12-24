<?php

declare(strict_types=1);

namespace App\Files;

use App\Models\File;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Throwable;

/**
 * A stored file handed to a new post as if its author had picked it again: it goes through the same
 * checks and processing and gets a row and bytes of its own, so neither post's deletion reaches the other's.
 */
final class CopiedUpload extends UploadedFile
{
    /** @param resource $handle a tmpfile(), which lives as long as this object holds it */
    private function __construct(private readonly mixed $handle, string $name, string $type)
    {
        parent::__construct(stream_get_meta_data($handle)['uri'], $name, $type, test: true);
    }

    /** Null when the stored bytes are gone, which leaves nothing to copy. */
    public static function of(File $file): ?self
    {
        $storage = app(FileStorage::class);
        try {
            $source = $storage->readStream($file);
        } catch (Throwable $e) {
            // Asked only after the read failed: the file can be deleted between the two.
            return $storage->exists($file) ? throw $e : null;
        }
        $handle = tmpfile();

        if ($handle === false || stream_copy_to_stream($source, $handle) === false || ! fflush($handle)) {
            throw new RuntimeException("Unable to copy the stored file [{$file->name}].");
        }
        fclose($source);

        return new self($handle, (string) $file->original_filename, (string) $file->type);
    }
}
