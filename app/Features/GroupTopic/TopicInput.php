<?php

declare(strict_types=1);

namespace App\Features\GroupTopic;

use App\Features\GroupTopic\Data\GroupTopicFormData;
use App\Rules\MaxBytes;
use App\Support\BodyFormat;

/** What a topic takes besides its pictures and its poll. The form and the AI tools both read it here. */
final class TopicInput
{
    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', MaxBytes::ofText()],
            'body' => ['required', 'string', MaxBytes::ofText()],
            'format' => ['sometimes', 'string', BodyFormat::authorable()],
        ];
    }

    /** @param  array<string, mixed>  $valid  what the rules let through */
    public static function data(array $valid, ?int $talkFromId = null, ?int $talkToId = null): GroupTopicFormData
    {
        return new GroupTopicFormData(
            name: $valid['name'],
            body: $valid['body'],
            format: BodyFormat::tryFrom($valid['format'] ?? ''),
            talkFromId: $talkFromId,
            talkToId: $talkToId,
        );
    }
}
