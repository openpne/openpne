<?php

declare(strict_types=1);

namespace App\Files;

use finfo;
use Symfony\Component\Mime\FileBinaryMimeTypeGuesser;
use Symfony\Component\Mime\FileinfoMimeTypeGuesser;
use Symfony\Component\Mime\MimeTypeGuesserInterface;
use Symfony\Component\Mime\MimeTypes;

/**
 * The type the app reads from a file's own bytes: here for a byte string, and as the first guesser of
 * Symfony's default MimeTypes, which UploadedFile::getMimeType() and the file validation rules ask.
 */
final class SniffedType implements MimeTypeGuesserInterface
{
    /** PHP 8.5's bundled libmagic answers an APNG as image/png and 8.6's as image/apng, so an APNG is read as the PNG it also is under both. */
    private const READ_AS = ['image/apng' => 'image/png'];

    /**
     * @param  list<MimeTypeGuesserInterface>  $guessers  Symfony's own, in the order its default MimeTypes tries them
     */
    public function __construct(private readonly array $guessers = [new FileinfoMimeTypeGuesser, new FileBinaryMimeTypeGuesser]) {}

    public static function install(): void
    {
        $mimeTypes = new MimeTypes;
        $mimeTypes->registerGuesser(new self);
        MimeTypes::setDefault($mimeTypes);
    }

    public static function ofBytes(string $bytes): ?string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        return is_string($mime) ? self::readAs($mime) : null;
    }

    /** Also for an upload's getMimeType(), which a Livewire upload answers by its own sniff rather than through Symfony. */
    public static function readAs(string $mime): string
    {
        return self::READ_AS[$mime] ?? $mime;
    }

    /**
     * $mimes and every raw answer read as one of them, for a Filament field's accepted types, which are held against Livewire's own sniff.
     *
     * @param  list<string>  $mimes
     * @return list<string>
     */
    public static function withRawNames(array $mimes): array
    {
        return [...$mimes, ...array_keys(array_intersect(self::READ_AS, $mimes))];
    }

    public function isGuesserSupported(): bool
    {
        foreach ($this->guessers as $guesser) {
            if ($guesser->isGuesserSupported()) {
                return true;
            }
        }

        return false;
    }

    public function guessMimeType(string $path): ?string
    {
        foreach ($this->guessers as $guesser) {
            if (! $guesser->isGuesserSupported()) {
                continue;
            }

            $mime = $guesser->guessMimeType($path);

            if ($mime !== null) {
                return self::readAs($mime);
            }
        }

        return null;
    }
}
