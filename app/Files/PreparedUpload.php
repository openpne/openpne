<?php

declare(strict_types=1);

namespace App\Files;

use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * An upload read, checked and processed, with nothing written yet: what FileUploader::save() has left to
 * do takes no longer than its writes. The canonical waits in a stream that leaves memory for a temporary
 * file once it is large, since a post holds one for each of its pictures.
 */
final readonly class PreparedUpload
{
    /** @param resource|null $canonicalBytes */
    private function __construct(
        public UploadedFile $upload,
        public string $type,
        public int $byteSize,
        public ?int $width,
        public ?int $height,
        public ?bool $animated,
        private ?string $canonicalMime,
        private mixed $canonicalBytes,
    ) {}

    public static function of(UploadedFile $upload, string $type, int $byteSize, ?ProcessedImage $canonical): self
    {
        return new self(
            $upload,
            $type,
            $byteSize,
            $canonical?->width,
            $canonical?->height,
            $canonical?->animated,
            $canonical?->mime,
            $canonical === null ? null : self::hold($canonical->bytes),
        );
    }

    public function canonical(): ?ProcessedImage
    {
        if ($this->canonicalBytes === null) {
            return null;
        }
        $bytes = stream_get_contents($this->canonicalBytes, offset: 0);
        if ($bytes === false) {
            throw new RuntimeException('Unable to read back a processed picture.');
        }

        return new ProcessedImage($bytes, (string) $this->canonicalMime, (int) $this->width, (int) $this->height, $this->animated);
    }

    /** @return resource */
    private static function hold(string $bytes)
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false || fwrite($stream, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Unable to hold a processed picture.');
        }

        return $stream;
    }
}
