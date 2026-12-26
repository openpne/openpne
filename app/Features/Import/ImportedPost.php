<?php

declare(strict_types=1);

namespace App\Features\Import;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/** One post as the browser read it out of an import file; format.ts says the same of a line of the file. */
final readonly class ImportedPost
{
    /** What a TEXT column holds of any text. */
    public const int MAX_BODY = 16000;

    private function __construct(
        public PostKind $kind,
        public string $origin,
        public CarbonImmutable $at,
        public string $authorId,
        public string $authorName,
        public string $title,
        public string $body,
        /** The message a message answers, or the topic a comment is on. */
        public ?string $parent,
    ) {}

    /** @return array<string, list<mixed>> */
    public static function rules(string $prefix): array
    {
        return [
            $prefix.'kind' => ['required', Rule::enum(PostKind::class)],
            $prefix.'id' => ['required', 'string', 'max:500'],
            // Before 1990 or far ahead is a file misread, not a post.
            $prefix.'at' => ['required', 'string', 'max:40', 'date', 'after:1990-01-01', 'before:tomorrow +1 day'],
            $prefix.'person' => ['required', 'array:id,name'],
            $prefix.'person.id' => ['required', 'string', 'max:500'],
            $prefix.'person.name' => ['required', 'string', 'max:255'],
            $prefix.'title' => ['nullable', 'required_if:'.$prefix.'kind,topic', 'string', 'max:255'],
            $prefix.'text' => ['present', 'nullable', 'string', 'max:'.self::MAX_BODY],
            $prefix.'replyTo' => ['nullable', 'string', 'max:500'],
            $prefix.'topic' => ['nullable', 'required_if:'.$prefix.'kind,comment', 'string', 'max:500'],
        ];
    }

    /** @param  array{kind: string, id: string, at: string, person: array{id: string, name: string}, title?: string|null, text: string|null, replyTo?: string|null, topic?: string|null}  $row */
    public static function of(array $row): self
    {
        $kind = PostKind::from($row['kind']);

        return new self(
            $kind,
            Origin::post($kind, $row['id']),
            // Without an offset it is on the site's clock.
            CarbonImmutable::parse($row['at'])->setTimezone(date_default_timezone_get()),
            $row['person']['id'],
            $row['person']['name'],
            $kind === PostKind::Topic ? (string) ($row['title'] ?? '') : '',
            str_replace(["\r\n", "\r"], "\n", (string) $row['text']),
            match (true) {
                $kind === PostKind::Message && isset($row['replyTo']) => Origin::post(PostKind::Message, $row['replyTo']),
                $kind === PostKind::Comment => Origin::post(PostKind::Topic, (string) ($row['topic'] ?? '')),
                default => null,
            },
        );
    }
}
