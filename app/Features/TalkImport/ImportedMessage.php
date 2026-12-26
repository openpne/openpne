<?php

declare(strict_types=1);

namespace App\Features\TalkImport;

use Carbon\CarbonImmutable;

/** One message as the browser read it out of an export. */
final readonly class ImportedMessage
{
    /** What a TEXT column holds of any text. */
    public const int MAX_BODY = 16000;

    private function __construct(
        public string $origin,
        public CarbonImmutable $at,
        public string $authorOrigin,
        public string $authorName,
        public string $body,
        public ?string $replyTo,
    ) {}

    /** @return array<string, list<mixed>> */
    public static function rules(string $prefix): array
    {
        return [
            $prefix.'key' => ['required', 'string', 'max:500'],
            // Before 1970 or far ahead is a file misread, not a conversation.
            $prefix.'at' => ['required', 'string', 'max:40', 'date', 'after:1990-01-01', 'before:tomorrow +1 day'],
            $prefix.'author' => ['required', 'array:key,name'],
            $prefix.'author.key' => ['required', 'string', 'max:500'],
            $prefix.'author.name' => ['required', 'string', 'max:255'],
            $prefix.'body' => ['present', 'nullable', 'string', 'max:'.self::MAX_BODY],
            $prefix.'replyTo' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @param  array{key: string, at: string, author: array{key: string, name: string}, body: string|null, replyTo?: string|null}  $row */
    public static function of(array $row): self
    {
        return new self(
            ImportSource::origin($row['key']),
            // Without an offset it is on the site's clock: LINE and WhatsApp write the time of the phone.
            CarbonImmutable::parse($row['at'])->setTimezone(date_default_timezone_get()),
            ImportSource::origin($row['author']['key']),
            $row['author']['name'],
            str_replace(["\r\n", "\r"], "\n", (string) $row['body']),
            isset($row['replyTo']) ? ImportSource::origin($row['replyTo']) : null,
        );
    }
}
