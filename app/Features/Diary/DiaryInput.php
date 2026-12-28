<?php

declare(strict_types=1);

namespace App\Features\Diary;

use App\Features\Diary\Data\DiaryFormData;
use App\Rules\MaxBytes;
use App\Support\BodyFormat;
use App\Support\Visibility;
use Illuminate\Validation\Rule;

/** What an entry of a diary takes besides its pictures and its poll. The form and the AI tools both read it here. */
final class DiaryInput
{
    /** Bytes, not characters: the TEXT column's own size, which MySQL enforces at insert, so no migrated value is locked out of re-editing. */
    public const MAX_BYTES = 65535;

    /** What an author may choose. op3 exists only on bodies migrated from OpenPNE 3. */
    public const FORMATS = [BodyFormat::Plain->value, BodyFormat::Markdown->value];

    /**
     * @param  Visibility|null  $current  the audience of an entry that is edited, as DiaryVisibility::options() takes it
     * @return array<string, list<mixed>>
     */
    public static function rules(?Visibility $current = null): array
    {
        return [
            'title' => ['nullable', 'string', new MaxBytes(self::MAX_BYTES)],
            'body' => ['required', 'string', new MaxBytes(self::MAX_BYTES)],
            'visibility' => ['required', DiaryVisibility::rule($current)],
            'format' => ['sometimes', 'string', Rule::in(self::FORMATS)],
        ];
    }

    /** @param  array<string, mixed>  $valid  what the rules let through */
    public static function data(array $valid, Visibility $visibility): DiaryFormData
    {
        return new DiaryFormData(
            title: $valid['title'] ?? '',
            body: $valid['body'],
            visibility: $visibility,
            // An AI sends "" for what it does not use, and Rule::in is not asked about a blank.
            format: BodyFormat::tryFrom($valid['format'] ?? ''),
        );
    }
}
