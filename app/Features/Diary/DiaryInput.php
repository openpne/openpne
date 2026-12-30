<?php

declare(strict_types=1);

namespace App\Features\Diary;

use App\Features\Diary\Data\DiaryFormData;
use App\Rules\MaxBytes;
use App\Support\BodyFormat;
use App\Support\Visibility;

/** What an entry of a diary takes besides its pictures and its poll. The form and the AI tools both read it here. */
final class DiaryInput
{
    /**
     * @param  Visibility|null  $current  the audience of an entry that is edited, as DiaryVisibility::options() takes it
     * @return array<string, list<mixed>>
     */
    public static function rules(?Visibility $current = null): array
    {
        return [
            'title' => ['nullable', 'string', MaxBytes::ofText()],
            'body' => ['required', 'string', MaxBytes::ofText()],
            'visibility' => ['required', DiaryVisibility::rule($current)],
            'format' => ['sometimes', 'string', BodyFormat::authorable()],
        ];
    }

    /** @param  array<string, mixed>  $valid  what the rules let through */
    public static function data(array $valid, Visibility $visibility): DiaryFormData
    {
        return new DiaryFormData(
            title: $valid['title'] ?? '',
            body: $valid['body'],
            visibility: $visibility,
            format: BodyFormat::tryFrom($valid['format'] ?? ''),
        );
    }
}
