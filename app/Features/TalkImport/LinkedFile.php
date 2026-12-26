<?php

declare(strict_types=1);

namespace App\Features\TalkImport;

use App\Files\AttachmentLimit;
use App\Files\UploadLimit;
use App\Outbound\OutboundException;
use App\Outbound\SafeHttpFetcher;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/** Fetches a file an export links to, from the service's own file servers alone. */
final class LinkedFile
{
    public function __construct(private readonly SafeHttpFetcher $fetcher) {}

    /** Null when the link does not answer with the file: expired, deleted there, or larger than this site takes. */
    public function fetch(ImportSource $source, #[\SensitiveParameter] string $url, string $name): ?UploadedFile
    {
        if (! self::served($source, $url)) {
            return null;
        }
        try {
            $answer = $this->fetcher->get($url, max(AttachmentLimit::bytes(), UploadLimit::bytes()));
        } catch (OutboundException) {
            return null;
        }
        // With a spent token Slack leads to its login page, and answers 200.
        if ($answer->status !== 200 || $answer->truncated || $answer->body === '' || ! self::served($source, $answer->url)
            || ($answer->mediaType() === 'text/html' && preg_match('/\.html?\z/i', $name) !== 1)) {
            return null;
        }

        return self::upload($answer->body, $name);
    }

    private static function served(ImportSource $source, string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['port'])
            && in_array(strtolower($parts['host'] ?? ''), $source->fileHosts(), true);
    }

    private static function upload(string $bytes, string $name): UploadedFile
    {
        $handle = tmpfile();
        if ($handle === false || fwrite($handle, $bytes) !== strlen($bytes) || ! fflush($handle)) {
            throw new RuntimeException('Unable to keep a fetched file for the import.');
        }

        return new class($handle, $name) extends UploadedFile
        {
            /** @param resource $handle a tmpfile(), which lives as long as this object holds it */
            public function __construct(private readonly mixed $handle, string $name)
            {
                parent::__construct(stream_get_meta_data($handle)['uri'], $name, test: true);
            }
        };
    }
}
