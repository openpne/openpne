<?php

namespace Tests\Support;

use App\Files\FileStorage;
use App\Files\StoredBytesMissingException;
use App\Models\File;

/** A backend outside the database: a rolled-back transaction leaves its bytes in place, so only compensation removes them. */
final class MemoryFileStorage implements FileStorage
{
    /** @var array<string, string> */
    private array $bytes = [];

    public function writeStream(File $file, $stream): void
    {
        $this->bytes[$file->name] = (string) stream_get_contents($stream);
    }

    public function readStream(File $file)
    {
        if (! isset($this->bytes[$file->name])) {
            throw new StoredBytesMissingException("No stored bytes for file [{$file->name}].");
        }

        $stream = fopen('php://temp', 'r+b');
        fwrite($stream, $this->bytes[$file->name]);
        rewind($stream);

        return $stream;
    }

    public function delete(File $file): void
    {
        unset($this->bytes[$file->name]);
    }

    public function exists(File $file): bool
    {
        return isset($this->bytes[$file->name]);
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_keys($this->bytes);
    }
}
